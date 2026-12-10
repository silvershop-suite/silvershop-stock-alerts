<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Service;

use Psr\Log\LoggerInterface;
use SilverShop\Model\Buyable;
use SilverShop\Model\Variation\Variation;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverShop\StockAlerts\Job\NotifyBackInStockJob;
use SilverShop\StockAlerts\Job\NotifyPriceDropJob;
use SilverShop\StockAlerts\Job\ScanStockAlertsJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\Email\Email;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;

/**
 * The orchestration layer for stock alerts: it upserts a {@link StockAlert} for an email + buyable, drives the
 * double-opt-in / unsubscribe lifecycle, sends the tokenised confirm and "back in stock" emails (sender identity
 * via silvershop-suite/store-profile when present), and does the one-shot restock dispatch: gathering the Verified
 * waiters for a buyable, claiming them one by one ({@see claim()}, so two runs at the same time never send twice),
 * emailing, and marking an alert Notified only when the mail server took the email. What goes wrong is logged and tried
 * again a limited number of times.
 *
 * It is the single place the opt-in policy and the send logic live, shared by the controller, the instant
 * {@link NotifyBackInStockJob}, the recurring {@link \SilverShop\StockAlerts\Job\ScanStockAlertsJob} backstop and
 * the {@link \SilverShop\StockAlerts\Task\SendStockAlertsTask} CLI runner. Mirrors silvershop-suite/newsletter's
 * NewsletterService (DOI decision table + sender identity) and silvershop-suite/reviews' service shape.
 */
class StockAlertService
{
    use Configurable;
    use Extensible;
    use Injectable;

    /**
     * Back-in-stock alerts on/off.
     */
    private static bool $back_in_stock_enabled = true;

    /**
     * Price-drop alerts on/off (v2). Works without silvershop/stock — it watches the buyable's own price.
     */
    private static bool $price_drop_enabled = true;

    /**
     * Minimum absolute drop (in the shop's base currency) below the subscribed-at price before a price-drop
     * notification fires — a floor to avoid spamming on a €0.01 wobble. 0 disables the absolute floor.
     */
    private static float $price_drop_min_absolute = 0.0;

    /**
     * Minimum percentage drop below the subscribed-at price before a price-drop notification fires. 0 disables it.
     */
    private static float $price_drop_min_percent = 0.0;

    /**
     * Auto re-arm a fired one-shot alert when the buyable goes out-of-stock again, so the next restock notifies
     * the same subscribers once more (instead of requiring them to re-subscribe). Off: the form and the emails promise
     * one email. Change those texts when turning it on.
     */
    private static bool $auto_rearm = false;

    /**
     * Require guests to confirm via a double-opt-in email before the alert is armed (GDPR-friendly).
     */
    private static bool $double_opt_in = true;

    /**
     * Logged-in members aren't emailed a confirm link for an address they have confirmed before
     * ({@see isConfirmedAddress()}). Any other address, also the one in their account, is confirmed first.
     */
    private static bool $member_auto_confirm = true;

    /**
     * Unconfirmed Pending alerts older than this many days are expired by the scan.
     */
    private static int $verify_ttl_days = 7;

    /**
     * Suppress a second notify to the same alert within this many minutes (a multi-write restock notifies once).
     */
    private static int $renotify_window_mins = 60;

    /**
     * Safety cap on how many alerts a single dispatch run sends. The scan sends the rest.
     */
    private static int $max_per_run = 100;

    /**
     * How often sending one alert is tried before it is marked Failed.
     */
    private static int $max_send_attempts = 5;

    /**
     * Minutes to wait after the first failed try. Each wait after that is three times as long: with 15 minutes and five
     * tries, the last one is ten hours after the first.
     */
    private static int $send_retry_mins = 15;

    /**
     * For this long nobody else may send an alert that a run is busy with. Far longer than sending one email takes; if
     * the run died halfway, the alert is free again after it.
     */
    private const CLAIM_MINS = 30;

    /**
     * Sender address for the alert emails; falls back to store-profile contact email, then the framework admin.
     */
    private static string $from_email = '';

    /**
     * How many emails this service could not send.
     */
    protected int $failedCount = 0;

    /**
     * Upsert an alert for an email + buyable and start the appropriate opt-in flow. Returns the record, or null
     * when the email or buyable is invalid.
     *
     * @param Buyable|DataObject $buyable
     * @param array{Source?: string, Member?: ?Member, Consent?: bool, Type?: string} $context
     */
    public function subscribe($buyable, string $email, array $context = []): ?StockAlert
    {
        $email = trim(mb_strtolower($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if (!is_object($buyable) || !$buyable instanceof DataObject || !$buyable->exists()) {
            return null;
        }

        $type = (string) ($context['Type'] ?? StockAlert::TYPE_BACK_IN_STOCK);
        $alert = $this->findOrMake($buyable, $email, $type);

        $alert->Source = (string) ($context['Source'] ?? 'pdp');
        if ($buyable->hasMethod('sellingPrice')) {
            $alert->SubscribedPrice = $this->sellingPrice($buyable);
        }
        $member = $context['Member'] ?? null;
        $isMember = $member instanceof Member && $member->exists();
        $isConfirmed = $isMember && $this->isConfirmedAddress($member, $email);
        if ($isConfirmed || ($isMember && !$alert->isInDB())) {
            $alert->MemberID = $member->ID;
        } elseif (!$alert->ConfirmedByMember && (int) $alert->MemberID !== ($isMember ? (int) $member->ID : 0)) {
            // Two people asked for this address, and nobody has shown that it is theirs: it is in neither account, so
            // typing somebody's address, before or after they do, is no way to see or stop their alert.
            $alert->MemberID = 0;
        }

        // Already armed and waiting: nothing to re-send, just keep it.
        if ($alert->Status === StockAlert::STATUS_VERIFIED) {
            $alert->write();

            return $alert;
        }

        $autoConfirm = ($isConfirmed && (bool) static::config()->get('member_auto_confirm'))
            || !(bool) static::config()->get('double_opt_in')
            || !empty($context['Consent']);

        if ($autoConfirm) {
            $alert->confirm();
            $alert->write();
        } else {
            $alert->Status = StockAlert::STATUS_PENDING;
            $alert->write();
            $alert->setConfirmationFailed(!$this->sendConfirmationEmail($alert));
        }

        $this->extend('onAfterSubscribe', $alert, $context);

        return $alert;
    }

    /**
     * Whether a member has shown that an address is theirs: they opened the link in an email to it while they were
     * logged in. The address in their account is no proof, because anybody can fill in any address there without
     * confirming it. A site that does check addresses can say so with the updateIsConfirmedAddress hook.
     */
    public function isConfirmedAddress(Member $member, string $email): bool
    {
        $isConfirmed = $member->exists() && StockAlert::get()->filter([
            'MemberID' => (int) $member->ID,
            'Email' => trim(mb_strtolower($email)),
            'ConfirmedByMember' => true,
        ])->exists();
        $this->extend('updateIsConfirmedAddress', $isConfirmed, $member, $email);

        return (bool) $isConfirmed;
    }

    /**
     * Confirm (double-opt-in) a pending alert by its token. One that has expired, was stopped or was sent stays that
     * way: check the status of what comes back.
     */
    public function confirmByToken(string $token): ?StockAlert
    {
        $alert = $this->byToken($token);
        if (!$alert || !$alert->isActive()) {
            return $alert;
        }
        if ($alert->Status === StockAlert::STATUS_PENDING) {
            $alert->confirm();
        }
        $this->linkToCurrentMember($alert);
        $alert->write();

        return $alert;
    }

    /**
     * Whoever has the token can read the email, so the alert belongs to the account they are logged in to.
     */
    private function linkToCurrentMember(StockAlert $alert): void
    {
        $member = Security::getCurrentUser();
        if ($member && $member->exists()) {
            $alert->MemberID = (int) $member->ID;
            $alert->ConfirmedByMember = true;
        }
    }

    /**
     * Sign up again with the token from an earlier confirmation email, for an alert that has expired, was stopped or was
     * sent. The token shows that the address is right, so there is nothing to confirm. Returns the alert that is now
     * waiting, or null when the token or the product no longer exists.
     */
    public function resubscribeByToken(string $token): ?StockAlert
    {
        $earlier = $this->byToken($token);
        if (!$earlier || $earlier->isActive()) {
            return $earlier ? $this->confirmByToken($token) : null;
        }
        $buyable = $earlier->getBuyable();
        if (!$buyable || !$earlier->getProduct()) {
            return null;
        }

        $alert = $this->findOrMake($buyable, (string) $earlier->Email, (string) $earlier->Type);
        if ($alert->Status === StockAlert::STATUS_VERIFIED) {
            return $alert;
        }
        if (!$alert->isInDB()) {
            $alert->Source = $earlier->Source;
            // Not the member who only typed this address.
            $alert->MemberID = $earlier->ConfirmedByMember ? (int) $earlier->MemberID : 0;
        }
        $this->linkToCurrentMember($alert);
        if ($buyable->hasMethod('sellingPrice')) {
            $alert->SubscribedPrice = $this->sellingPrice($buyable);
        }
        $alert->confirm();
        $alert->write();
        $context = ['Source' => (string) $alert->Source, 'Type' => (string) $alert->Type];
        $this->extend('onAfterSubscribe', $alert, $context);

        return $alert;
    }

    /**
     * Whether the same customer is (also) waiting for the same thing with another alert than this one.
     */
    public function isWaitingElsewhere(StockAlert $alert): bool
    {
        return StockAlert::get()->filter([
            'Email' => (string) $alert->Email,
            'BuyableClass' => (string) $alert->BuyableClass,
            'BuyableID' => (int) $alert->BuyableID,
            'Type' => (string) $alert->Type,
            'Status' => StockAlert::STATUS_VERIFIED,
        ])->exclude('ID', (int) $alert->ID)->exists();
    }

    /**
     * Unsubscribe an alert by the key in its unsubscribe link, or by its token (the links in emails up to 1.2.0).
     */
    public function unsubscribeByToken(string $token): ?StockAlert
    {
        $alert = $this->byUnsubscribeKey($token) ?? $this->byToken($token);
        if (!$alert) {
            return null;
        }
        if ($alert->Status !== StockAlert::STATUS_UNSUBSCRIBED) {
            $alert->markUnsubscribed();
            $alert->write();
        }

        return $alert;
    }

    /**
     * Queue an instant back-in-stock dispatch for a buyable — but only when there is a Verified waiter, so the
     * queue stays clean on the (common) restock with nobody waiting.
     *
     * @param Buyable|DataObject $buyable
     */
    public function enqueueBackInStock($buyable): void
    {
        if (!(bool) static::config()->get('back_in_stock_enabled')) {
            return;
        }
        if (!is_object($buyable) || !$buyable instanceof DataObject || !$buyable->exists()) {
            return;
        }
        if (!$this->matchingAlerts($buyable, [StockAlert::STATUS_VERIFIED])->exists()) {
            return;
        }

        NotifyBackInStockJob::enqueue($buyable);
    }

    /**
     * Send the one-shot "back in stock" email to every Verified waiter on a buyable (buyable-level and, for a
     * variation, its product-level waiters). Each row is claimed first, so two runs never send the same one, and becomes
     * Notified when the email is on its way. Returns the number of emails sent; {@see getFailedCount()} has the rest.
     *
     * @param Buyable|DataObject $buyable
     */
    public function notifyBackInStock($buyable): int
    {
        if (!(bool) static::config()->get('back_in_stock_enabled')) {
            return 0;
        }
        if (!is_object($buyable) || !$buyable instanceof DataObject || !$buyable->exists()) {
            return 0;
        }

        return $this->onLiveSite(function () use ($buyable): int {
            // Sold out again before the queue or a next try came to it: they keep waiting.
            if ($this->isSoldOut($buyable)) {
                return 0;
            }

            return $this->dispatch(
                $this->due($this->matchingAlerts($buyable, [StockAlert::STATUS_VERIFIED]))
                    ->limit($this->maxPerRun() + 1),
                fn (StockAlert $alert): bool => $this->sendBackInStock($alert)
            );
        });
    }

    /**
     * Queue an instant price-drop dispatch for a buyable — only when a Verified price-drop waiter exists whose
     * subscribed-at price now qualifies (so the queue stays clean on a price change nobody is watching for).
     *
     * @param Buyable|DataObject $buyable
     */
    public function enqueuePriceDrop($buyable): void
    {
        if (!(bool) static::config()->get('price_drop_enabled')) {
            return;
        }
        if (!is_object($buyable) || !$buyable instanceof DataObject || !$buyable->exists()) {
            return;
        }
        if (!$this->hasQualifyingPriceDropWaiter($buyable)) {
            return;
        }

        NotifyPriceDropJob::enqueue($buyable);
    }

    /**
     * Send the one-shot price-drop email to every Verified price-drop waiter whose subscribed-at price is now
     * above the buyable's current selling price by the configured floor. When the buyable is a product its
     * variations are swept too, so a base-price drop that cascades (PriceVariationsFromBase / price fallback)
     * reaches the variation-level waiters as well. Each row is claimed before sending (one-shot, retry-safe).
     *
     * @param Buyable|DataObject $buyable
     */
    public function notifyPriceDrop($buyable): int
    {
        if (!(bool) static::config()->get('price_drop_enabled')) {
            return 0;
        }
        if (!is_object($buyable) || !$buyable instanceof DataObject || !$buyable->exists()) {
            return 0;
        }

        return $this->onLiveSite(function () use ($buyable): int {
            $sent = 0;
            foreach ($this->priceDropSubjects($buyable) as $subject) {
                try {
                    $sent += $this->dispatchPriceDropFor($subject);
                } catch (\Throwable $error) {
                    self::logError(sprintf('%s #%d could not be checked', $subject->ClassName, $subject->ID), $error);
                }
            }

            return $sent;
        });
    }

    /**
     * Re-arm the fired one-shot alerts on a buyable so they will notify again — used when a product goes
     * out-of-stock again after a restock (an out→in→out cycle). Flips Notified back to Verified for the
     * matching back-in-stock alerts (buyable-level and, for a variation, its product-level waiters). Returns
     * the number re-armed. A no-op unless auto_rearm is on.
     *
     * @param Buyable|DataObject $buyable
     */
    public function rearm($buyable, string $type = StockAlert::TYPE_BACK_IN_STOCK): int
    {
        if (!(bool) static::config()->get('auto_rearm')) {
            return 0;
        }
        if (!is_object($buyable) || !$buyable instanceof DataObject || !$buyable->exists()) {
            return 0;
        }

        $count = 0;
        foreach ($this->matchingAlerts($buyable, [StockAlert::STATUS_NOTIFIED], $type) as $alert) {
            if (!$alert instanceof StockAlert) {
                continue;
            }
            $alert->rearm();
            $alert->write();
            $count++;
        }

        return $count;
    }

    /**
     * Claim + send the price-drop email for each qualifying Verified waiter on a single buyable. Shared by the
     * per-buyable and per-variation sweep.
     *
     * @param mixed $buyable
     */
    protected function dispatchPriceDropFor($buyable): int
    {
        if (!$buyable instanceof DataObject || !$buyable->hasMethod('sellingPrice')) {
            return 0;
        }
        $newPrice = $this->sellingPrice($buyable);

        return $this->dispatch(
            $this->due(StockAlert::get()->filter([
                'BuyableClass' => $buyable->ClassName,
                'BuyableID' => (int) $buyable->ID,
                'Type' => StockAlert::TYPE_PRICE_DROP,
                'Status' => StockAlert::STATUS_VERIFIED,
                'SubscribedPrice:GreaterThan' => $newPrice,
            ])),
            fn (StockAlert $alert): bool => $this->sendPriceDrop($alert),
            fn (StockAlert $alert): bool => $this->priceDropQualifies((float) $alert->SubscribedPrice, $newPrice)
        );
    }

    /**
     * Of these alerts, the ones that nobody is sending and that don't have to wait for a next try.
     */
    protected function due(DataList $alerts): DataList
    {
        $alerts = $alerts->filterAny([
            'SendAfter' => null,
            'SendAfter:LessThanOrEqual' => DBDatetime::now()->getValue(),
        ]);
        // A multi-write restock notifies once (a Verified row normally has no NotifiedAt).
        $window = (int) static::config()->get('renotify_window_mins');

        return $window > 0
            ? $alerts->filterAny(['NotifiedAt' => null, 'NotifiedAt:LessThanOrEqual' => $this->minutesFromNow(-$window)])
            : $alerts;
    }

    /**
     * Claim, send and mark alerts one by one, at most `max_per_run`. Whatever goes wrong with one of them is logged and
     * doesn't stop the others. Returns the number sent.
     *
     * @param callable(StockAlert): bool $send
     * @param (callable(StockAlert): bool)|null $isWanted
     */
    protected function dispatch(DataList $candidates, callable $send, ?callable $isWanted = null): int
    {
        $cap = $this->maxPerRun();
        $failedBefore = $this->failedCount;
        $sent = 0;
        $tried = 0;
        $isMoreLeft = false;

        /** @var list<StockAlert> $alerts all of them now: the loop changes the table it reads from */
        $alerts = $candidates->toArray();
        foreach ($alerts as $candidate) {
            try {
                // Nothing to link to: gone, or not published at the moment.
                if (($isWanted && !$isWanted($candidate)) || !$candidate->getProduct()) {
                    continue;
                }
                if ($tried >= $cap) {
                    $isMoreLeft = true;
                    break;
                }
                $alert = $this->claim($candidate);
                if (!$alert) {
                    continue;
                }
                $tried++;
                if ($send($alert)) {
                    $sent++;
                    $this->markSent($alert);
                } else {
                    $this->failedCount++;
                    $this->planRetry($alert);
                }
            } catch (\Throwable $error) {
                self::logError(sprintf('Alert #%d could not be handled', $candidate->ID), $error);
            }
        }

        // Somebody has to come back for the rest.
        if ($isMoreLeft || $this->failedCount > $failedBefore) {
            try {
                ScanStockAlertsJob::scheduleNext();
            } catch (\Throwable $error) {
                self::logError('The repeating scan could not be planned', $error);
            }
        }

        return $sent;
    }

    /**
     * Take an alert, so that this run is the only one that sends it. One UPDATE does the checking and the taking, and
     * the database handles those one after the other: of two runs that saw the same alert, the second no longer finds
     * the number of tries it saw, changes no row and leaves it alone. Returns the alert as it is now, or null.
     */
    protected function claim(StockAlert $candidate): ?StockAlert
    {
        $attempts = (int) $candidate->SendAttempts;
        if ($attempts >= $this->maxAttempts()) {
            // The last try never came back.
            $this->planRetry($candidate);

            return null;
        }

        $update = SQLUpdate::create(sprintf('"%s"', StockAlert::getSchema()->baseDataTable(StockAlert::class)));
        $update->assign('"SendAttempts"', $attempts + 1);
        $update->assign('"SendAfter"', $this->minutesFromNow(self::CLAIM_MINS));
        $update->addWhere([
            '"ID"' => (int) $candidate->ID,
            '"Status"' => StockAlert::STATUS_VERIFIED,
            '"SendAttempts"' => $attempts,
        ]);
        $update->execute();
        if (DB::affected_rows() !== 1) {
            return null;
        }

        return StockAlert::get()->byID((int) $candidate->ID);
    }

    /**
     * The email is on its way. If that can't be saved in the normal way (an extension or a rule of the project refuses
     * it), it is still written down: otherwise the customer would get it again.
     */
    protected function markSent(StockAlert $alert): void
    {
        try {
            $alert->markNotified();
            $alert->write();
        } catch (\Throwable $error) {
            self::logError(sprintf('Alert #%d was sent, but saving that went wrong', $alert->ID), $error);
            SQLUpdate::create(
                sprintf('"%s"', StockAlert::getSchema()->baseDataTable(StockAlert::class)),
                [
                    '"Status"' => StockAlert::STATUS_NOTIFIED,
                    '"NotifiedAt"' => DBDatetime::now()->getValue(),
                    '"SendAfter"' => null,
                ],
                ['"ID"' => (int) $alert->ID]
            )->execute();
        }
    }

    /**
     * Sending failed: wait a while, three times as long as the time before, or give up after the last try.
     */
    protected function planRetry(StockAlert $alert): void
    {
        $attempts = (int) $alert->SendAttempts;
        if ($attempts >= $this->maxAttempts()) {
            $alert->markFailed();
            self::logError(sprintf('Alert #%d was given up after %d tries', $alert->ID, $attempts));
        } else {
            $wait = max(1, (int) static::config()->get('send_retry_mins')) * 3 ** max(0, $attempts - 1);
            $alert->SendAfter = $this->minutesFromNow($wait);
        }
        $alert->write();
    }

    protected function maxPerRun(): int
    {
        return max(1, (int) static::config()->get('max_per_run'));
    }

    protected function maxAttempts(): int
    {
        return max(1, (int) static::config()->get('max_send_attempts'));
    }

    protected function minutesFromNow(int $minutes): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $minutes * 60);
    }

    /**
     * How many emails this service could not send (they are tried again, see the log).
     */
    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    /**
     * Whether it can't be ordered (any more). Both have to say so: something without stock records has no available
     * stock, but can be ordered.
     *
     * @param mixed $buyable
     */
    protected function isSoldOut($buyable): bool
    {
        return $buyable->hasMethod('hasAvailableStock')
            && !$buyable->hasAvailableStock()
            && $buyable->hasMethod('canPurchase')
            && !$buyable->canPurchase();
    }

    /**
     * Whether a drop from the subscribed-at price to the new price clears both configured floors.
     */
    public function priceDropQualifies(float $subscribedPrice, float $newPrice): bool
    {
        // The new price must actually be lower than the price watched at subscribe.
        if (!($newPrice < $subscribedPrice)) {
            return false;
        }

        $drop = $subscribedPrice - $newPrice;
        $minAbsolute = (float) static::config()->get('price_drop_min_absolute');
        if ($minAbsolute > 0 && $drop < $minAbsolute) {
            return false;
        }

        $minPercent = (float) static::config()->get('price_drop_min_percent');
        if ($minPercent > 0 && $subscribedPrice > 0 && ($drop / $subscribedPrice * 100) < $minPercent) {
            return false;
        }

        return true;
    }

    /**
     * The buyables to sweep for a price-drop dispatch: the buyable itself, plus (when it is a product with
     * variations) each of its variations, since a base-price drop can cascade to variation selling prices.
     *
     * @param mixed $buyable
     * @return list<DataObject>
     */
    protected function priceDropSubjects($buyable): array
    {
        $subjects = [$buyable];

        $isVariation = class_exists(Variation::class) && $buyable instanceof Variation;
        $dynamic = $this->asDynamic($buyable);
        if (!$isVariation && $dynamic->hasMethod('Variations')) {
            foreach ($dynamic->Variations() as $variation) {
                if ($variation && $variation->exists()) {
                    $subjects[] = $variation;
                }
            }
        }

        return $subjects;
    }

    /**
     * Whether any Verified price-drop waiter on the buyable (or, for a product, its variations) now qualifies.
     *
     * @param mixed $buyable
     */
    protected function hasQualifyingPriceDropWaiter($buyable): bool
    {
        foreach ($this->priceDropSubjects($buyable) as $subject) {
            if (!$subject instanceof DataObject || !$subject->hasMethod('sellingPrice')) {
                continue;
            }
            $newPrice = $this->sellingPrice($subject);
            $waiters = StockAlert::get()->filter([
                'BuyableClass' => $subject->ClassName,
                'BuyableID' => (int) $subject->ID,
                'Type' => StockAlert::TYPE_PRICE_DROP,
                'Status' => StockAlert::STATUS_VERIFIED,
            ]);
            foreach ($waiters as $waiter) {
                if ($this->priceDropQualifies((float) $waiter->SubscribedPrice, $newPrice)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Send the "price dropped" email. Logs it and returns false (without throwing) when sending fails.
     */
    public function sendPriceDrop(StockAlert $alert): bool
    {
        try {
            Email::create()
                ->setHTMLTemplate('SilverShop\\StockAlerts\\Email\\PriceDropEmail')
                ->setPlainTemplate('SilverShop\\StockAlerts\\Email\\PriceDropEmailPlain')
                ->setData($this->emailData($alert))
                ->setTo($alert->Email)
                ->setFrom($this->senderEmail(), $this->senderName())
                ->setSubject(_t(
                    self::class . '.PriceDropSubject',
                    'The price dropped on {product}',
                    ['product' => $alert->getBuyableTitle()]
                ))
                ->send();

            return true;
        } catch (\Throwable $error) {
            self::logError(sprintf('The email for alert #%d could not be sent', $alert->ID), $error);

            return false;
        }
    }

    /**
     * Safety-net scan: for every buyable with Verified waiters, re-check and dispatch anything the write/publish
     * hooks missed (bulk imports, direct SQL, seeded stock, scripted price changes); also prune expired Pending
     * rows. Covers both back-in-stock (availability flip) and price-drop (current selling price vs the subscribed
     * baseline), and tries again what could not be sent before. One product that can't be checked is logged and doesn't
     * stop the others. Returns a counts summary.
     *
     * @return array{checked:int, notified:int, priceDropNotified:int, expired:int, failed:int}
     */
    public function scanAndNotify(): array
    {
        return $this->onLiveSite(fn (): array => $this->scan());
    }

    /**
     * @return array{checked:int, notified:int, priceDropNotified:int, expired:int, failed:int}
     */
    private function scan(): array
    {
        $failedBefore = $this->failedCount;
        $expired = $this->pruneExpired();

        $seen = [];
        $checked = 0;
        $notified = 0;
        $priceDropNotified = 0;

        if ((bool) static::config()->get('back_in_stock_enabled')) {
            $waiting = StockAlert::get()->filter([
                'Type' => StockAlert::TYPE_BACK_IN_STOCK,
                'Status' => StockAlert::STATUS_VERIFIED,
            ]);
            foreach ($waiting as $alert) {
                $key = $alert->BuyableClass . '|' . $alert->BuyableID;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $checked++;

                try {
                    $buyable = $alert->getBuyable();
                    if (!$buyable || !$buyable->hasMethod('hasAvailableStock')) {
                        continue;
                    }
                    if ($buyable->hasAvailableStock()) {
                        $notified += $this->notifyBackInStock($buyable);
                    }
                } catch (\Throwable $error) {
                    self::logError(sprintf('%s could not be checked', str_replace('|', ' #', $key)), $error);
                }
            }
        }

        if ((bool) static::config()->get('price_drop_enabled')) {
            $seenPrice = [];
            $watching = StockAlert::get()->filter([
                'Type' => StockAlert::TYPE_PRICE_DROP,
                'Status' => StockAlert::STATUS_VERIFIED,
            ]);
            foreach ($watching as $alert) {
                $key = $alert->BuyableClass . '|' . $alert->BuyableID;
                if (isset($seenPrice[$key])) {
                    continue;
                }
                $seenPrice[$key] = true;
                $checked++;

                try {
                    $buyable = $alert->getBuyable();
                    if ($buyable) {
                        $priceDropNotified += $this->notifyPriceDrop($buyable);
                    }
                } catch (\Throwable $error) {
                    self::logError(sprintf('%s could not be checked', str_replace('|', ' #', $key)), $error);
                }
            }
        }

        return [
            'checked' => $checked,
            'notified' => $notified,
            'priceDropNotified' => $priceDropNotified,
            'expired' => $expired,
            'failed' => $this->failedCount - $failedBefore,
        ];
    }

    /**
     * The alerts that were marked as sent, or given up, since a moment: for putting them back on the list when those
     * emails never arrived. Newest first, and not for somebody who is waiting again already.
     *
     * @return list<StockAlert>
     */
    public function alertsToResend(string $since): array
    {
        $ids = array_merge(
            StockAlert::get()->filter([
                'Status' => StockAlert::STATUS_NOTIFIED,
                'NotifiedAt:GreaterThanOrEqual' => $since,
            ])->column('ID'),
            StockAlert::get()->filter([
                'Status' => StockAlert::STATUS_FAILED,
                'LastEdited:GreaterThanOrEqual' => $since,
            ])->column('ID')
        );

        $alerts = [];
        foreach (StockAlert::get()->filter('ID', $ids ?: [0])->sort('ID', 'DESC') as $alert) {
            $key = implode('|', [$alert->Email, $alert->BuyableClass, $alert->BuyableID, $alert->Type]);
            if (!isset($alerts[$key]) && !$this->isWaitingElsewhere($alert)) {
                $alerts[$key] = $alert;
            }
        }

        return array_values($alerts);
    }

    /**
     * Expire unconfirmed Pending alerts older than the verify TTL. Returns the number expired.
     */
    public function pruneExpired(): int
    {
        $days = (int) static::config()->get('verify_ttl_days');
        if ($days <= 0) {
            return 0;
        }
        $cutoff = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
        $stale = StockAlert::get()
            ->filter('Status', StockAlert::STATUS_PENDING)
            ->filter('Created:LessThan', $cutoff);

        $count = 0;
        foreach ($stale as $alert) {
            $alert->markExpired();
            $alert->write();
            $count++;
        }

        return $count;
    }

    /**
     * The alerts waiting on a buyable: its own, plus — when the buyable is a variation — the product-level waiters
     * (who subscribed to the whole product). Returns a DataList filtered to the given statuses.
     *
     * @param mixed $buyable
     * @param list<string> $statuses
     * @return \SilverStripe\ORM\DataList
     */
    public function matchingAlerts($buyable, array $statuses, string $type = StockAlert::TYPE_BACK_IN_STOCK)
    {
        $pairs = [[$buyable->ClassName, (int) $buyable->ID]];

        // A variation also matches its product-level waiters. Detect via instanceof (core Variation is always
        // present) rather than silvershop/stock's isVariation() helper, so this resolves for the core-only
        // price-drop path too.
        if (class_exists(Variation::class) && $buyable instanceof Variation) {
            $product = $buyable->Product();
            if ($product && $product->exists()) {
                $pairs[] = [$product->ClassName, (int) $product->ID];
            }
        }

        $ids = [];
        foreach ($pairs as [$class, $id]) {
            $matches = StockAlert::get()
                ->filter([
                    'BuyableClass' => $class,
                    'BuyableID' => $id,
                    'Type' => $type,
                    'Status' => $statuses,
                ])
                ->column('ID');
            foreach ($matches as $matchId) {
                $ids[(int) $matchId] = true;
            }
        }

        return StockAlert::get()->filter('ID', array_keys($ids) ?: [0]);
    }

    /**
     * How many customers are waiting (Pending + Verified) on a product — counting its variation waiters too.
     * Powers the admin "N waiting" count.
     *
     * @param DataObject $product
     */
    public function waitingCount($product): int
    {
        if (!is_object($product) || !$product instanceof DataObject || !$product->exists()) {
            return 0;
        }

        $pairs = [[$product->ClassName, (int) $product->ID]];
        $dynamic = $this->asDynamic($product);
        if ($dynamic->hasMethod('Variations')) {
            foreach ($dynamic->Variations() as $variation) {
                $pairs[] = [$variation->ClassName, (int) $variation->ID];
            }
        }

        $ids = [];
        foreach ($pairs as [$class, $id]) {
            $matches = StockAlert::get()
                ->filter([
                    'BuyableClass' => $class,
                    'BuyableID' => $id,
                    'Status' => [StockAlert::STATUS_PENDING, StockAlert::STATUS_VERIFIED],
                ])
                ->column('ID');
            foreach ($matches as $matchId) {
                $ids[(int) $matchId] = true;
            }
        }

        return count($ids);
    }

    /**
     * Send the double-opt-in confirmation email. Logs it and returns false (without throwing) when sending fails.
     */
    public function sendConfirmationEmail(StockAlert $alert): bool
    {
        try {
            $subject = $alert->isPriceDrop()
                ? _t(
                    self::class . '.ConfirmSubjectPriceDrop',
                    'Confirm your price-drop alert for {product}',
                    ['product' => $alert->getBuyableTitle()]
                )
                : _t(
                    self::class . '.ConfirmSubject',
                    'Confirm your back-in-stock alert for {product}',
                    ['product' => $alert->getBuyableTitle()]
                );

            Email::create()
                ->setHTMLTemplate('SilverShop\\StockAlerts\\Email\\ConfirmStockAlertEmail')
                ->setPlainTemplate('SilverShop\\StockAlerts\\Email\\ConfirmStockAlertEmailPlain')
                ->setData($this->emailData($alert))
                ->setTo($alert->Email)
                ->setFrom($this->senderEmail(), $this->senderName())
                ->setSubject($subject)
                ->send();

            return true;
        } catch (\Throwable $error) {
            self::logError(sprintf('The email for alert #%d could not be sent', $alert->ID), $error);

            return false;
        }
    }

    /**
     * Send the "back in stock" email. Logs it and returns false (without throwing) when sending fails.
     */
    public function sendBackInStock(StockAlert $alert): bool
    {
        try {
            Email::create()
                ->setHTMLTemplate('SilverShop\\StockAlerts\\Email\\BackInStockEmail')
                ->setPlainTemplate('SilverShop\\StockAlerts\\Email\\BackInStockEmailPlain')
                ->setData($this->emailData($alert))
                ->setTo($alert->Email)
                ->setFrom($this->senderEmail(), $this->senderName())
                ->setSubject(_t(
                    self::class . '.BackInStockSubject',
                    '{product} is back in stock',
                    ['product' => $alert->getBuyableTitle()]
                ))
                ->send();

            return true;
        } catch (\Throwable $error) {
            self::logError(sprintf('The email for alert #%d could not be sent', $alert->ID), $error);

            return false;
        }
    }

    /**
     * Shared template data for both emails.
     */
    public function emailData(StockAlert $alert): ArrayData
    {
        $product = $alert->getProduct();
        $buyable = $alert->getBuyable();
        $currentPrice = null;
        if ($buyable && $buyable->hasMethod('sellingPrice')) {
            try {
                $currentPrice = $this->sellingPrice($buyable);
            } catch (\Throwable $error) {
                // Only the price-drop email is about the price.
                if ($alert->isPriceDrop()) {
                    throw $error;
                }
                self::logError(sprintf('Alert #%d is sent without a price', $alert->ID), $error);
            }
        }

        $data = ArrayData::create([
            'ShopName' => $this->senderName(),
            'Email' => $alert->Email,
            'Type' => $alert->Type,
            'IsPriceDrop' => $alert->isPriceDrop(),
            'BuyableTitle' => $alert->getBuyableTitle(),
            'ProductTitle' => $product ? (string) $product->getTitle() : $alert->getBuyableTitle(),
            // Only what was chosen ("Size:M, Colour:Red", a date); empty for a product without variations.
            'VariationTitle' => $product && $product !== $buyable ? (string) $buyable->getTitle() : '',
            'BuyableLink' => $alert->BuyableLink(),
            'ConfirmLink' => $alert->ConfirmLink(),
            'UnsubscribeLink' => $alert->UnsubscribeLink(),
            // Price-drop figures (null-safe; only the PriceDropEmail template reads them). ShopCurrency so Nice()
            // renders the shop's currency symbol (plain DBCurrency defaults to $).
            'SubscribedPrice' => $alert->dbObject('SubscribedPrice'),
            'CurrentPrice' => $currentPrice !== null ? ShopCurrency::create()->setValue($currentPrice) : null,
        ]);
        $this->extend('updateEmailData', $data, $alert);

        return $data;
    }

    public function senderEmail(): string
    {
        $configured = (string) static::config()->get('from_email');
        if ($configured) {
            return $configured;
        }

        $siteConfig = SiteConfig::current_site_config();
        if ($siteConfig->hasField('ContactEmail') && $siteConfig->ContactEmail) {
            return (string) $siteConfig->ContactEmail;
        }

        $admin = Email::config()->get('admin_email');
        if (is_array($admin)) {
            $admin = array_key_first($admin) ?: '';
        }

        return $admin ?: ('no-reply@' . (parse_url(Director::absoluteBaseURL(), PHP_URL_HOST) ?: 'example.com'));
    }

    public function senderName(): string
    {
        $siteConfig = SiteConfig::current_site_config();
        if ($siteConfig->hasMethod('StoreProfileName')) {
            $name = $siteConfig->StoreProfileName();
            if ($name) {
                return (string) $name;
            }
        }

        return (string) $siteConfig->Title;
    }

    /**
     * Find the active (Pending/Verified) alert for this email + buyable + type, or make a fresh one. A
     * Notified/Expired/Unsubscribed/Failed row is not reused: signing up again is a new sign-up.
     *
     * @param Buyable|DataObject $buyable
     */
    protected function findOrMake($buyable, string $email, string $type): StockAlert
    {
        $existing = StockAlert::get()
            ->filter([
                'Email' => $email,
                'BuyableClass' => $buyable->ClassName,
                'BuyableID' => (int) $buyable->ID,
                'Type' => $type,
                'Status' => [StockAlert::STATUS_PENDING, StockAlert::STATUS_VERIFIED],
            ])
            ->first();
        if ($existing) {
            return $existing;
        }

        $alert = StockAlert::create();
        $alert->Email = $email;
        $alert->Type = $type;
        $alert->BuyableClass = (string) $buyable->ClassName;
        $alert->BuyableID = (int) $buyable->ID;

        return $alert;
    }

    protected function byToken(string $token): ?StockAlert
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        return StockAlert::get()->filter('Token', $token)->first();
    }

    protected function byUnsubscribeKey(string $key): ?StockAlert
    {
        if (!preg_match('/^(\d+)-[0-9a-f]{32}$/', trim($key), $matches)) {
            return null;
        }
        $alert = StockAlert::get()->byID((int) $matches[1]);

        return $alert && hash_equals($alert->getUnsubscribeKey(), trim($key)) ? $alert : null;
    }

    /**
     * @param mixed $buyable
     */
    protected function sellingPrice($buyable): float
    {
        return self::withRequest(static fn (): float => (float) $buyable->sellingPrice());
    }

    /**
     * Do something the way a visitor would get it, whoever runs it: with a request ({@see withRequest()}), and on the
     * live site. Tasks and jobs started in the browser work with drafts, so without this an email could have a price or
     * a link that isn't public.
     */
    protected function onLiveSite(callable $callback): mixed
    {
        return self::withRequest(static fn (): mixed => Versioned::withVersionedMode(
            static function () use ($callback): mixed {
                Versioned::set_stage(Versioned::LIVE);
                self::forgetStock();

                return $callback();
            }
        ));
    }

    /**
     * Do something that needs a request, also where there is none. On the command line (a cron job) asking for a price
     * throws without one: silvershop/core looks in the session for the currency, and modules such as silvershop/discounts
     * can look there too. Everything is as it was afterwards, for the other jobs in the same run.
     */
    public static function withRequest(callable $callback): mixed
    {
        $injector = Injector::inst();
        $current = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        if (!Director::is_cli() || Controller::curr() || ($current instanceof HTTPRequest && $current->hasSession())) {
            return $callback();
        }

        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));
        $injector->registerService($request, HTTPRequest::class);
        try {
            return $callback();
        } finally {
            if ($current) {
                $injector->registerService($current, HTTPRequest::class);
            } else {
                $injector->unregisterNamedObject(HTTPRequest::class);
            }
        }
    }

    /**
     * Let silvershop/stock read the stock again. It remembers what it read for the whole request, and a queue that
     * handles many jobs is one long request.
     */
    public static function forgetStock(): void
    {
        /** @var string $stock only suggested */
        $stock = 'SilverShop\Stock\Extensions\ProductStockExtension';
        if (method_exists($stock, 'flushStockCache')) {
            $stock::flushStockCache();
        }
    }

    /**
     * To the site's log (and, from a queued job, to its messages in the CMS).
     */
    public static function logError(string $message, ?\Throwable $error = null): void
    {
        Injector::inst()->get(LoggerInterface::class)->error(
            'Stock alerts: ' . $message . ($error ? ': ' . $error->getMessage() : ''),
            $error ? ['exception' => $error] : []
        );
    }

    /**
     * Ensure a current HTTPRequest is registered, and leave it there: for a command that is only about alerts. Anything
     * else uses {@see withRequest()}. In a web context a controller is already current, so this is a no-op.
     */
    public static function ensureRequest(): void
    {
        if (!Director::is_cli()) {
            return;
        }
        try {
            $request = new HTTPRequest('GET', '/');
            $request->setSession(new Session([]));
            Injector::inst()->registerService($request, HTTPRequest::class);
        } catch (\Throwable) {
            // Best-effort — if the request cannot be set up, the per-buyable dispatch still guards its own calls.
        }
    }

    /**
     * Launder a buyable to mixed so its optional silvershop/stock / Variation methods (hasAvailableStock,
     * isVariation, Product, ...), reached via hasMethod()/__call, analyse cleanly whether or not those modules are
     * present. Mirrors silvershop-suite/storefront's StorefrontStockExtension.
     *
     * @param mixed $buyable
     * @return mixed
     */
    protected function asDynamic($buyable)
    {
        return $buyable;
    }
}
