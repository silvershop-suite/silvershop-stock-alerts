<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Model;

use SilverShop\Model\Buyable;
use SilverShop\Model\Variation\Variation;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverShop\StockAlerts\Job\ScanStockAlertsJob;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * A single customer's subscription to be told when a {@link Buyable} (a whole {@link \SilverShop\Page\Product}
 * or a specific {@link \SilverShop\Model\Variation\Variation}) is available again — "email me when it's back".
 *
 * It mirrors {@link \SilverShop\Newsletter\Model\NewsletterSubscription}'s consent shape (explicit
 * {@link $Consent} + {@link $ConsentAt} + {@link $Source}) and {@link \SilverShop\Reviews\Model\ReviewInvitation}'s
 * tokenised landing idiom: the {@link $Token} backs the one-click double-opt-in confirm link, so no login is needed.
 * Only the confirmation email has it: it proves that somebody can read that mailbox. The unsubscribe link, which is
 * also on the account page, has a key that is made from it. The subject is a manual polymorph ({@link $BuyableClass} + {@link $BuyableID}), resolved
 * exactly like {@link \SilverShop\Stock\Model\ProductWarehouseStock::getBuyable()} (Variation ?: Product).
 *
 * Lifecycle: Pending (awaiting confirm) → Verified (armed) → Notified (the email was handed to the mail server).
 * Expired (unconfirmed too long), Unsubscribed and Failed (every try to send it went wrong) are terminal, and one
 * sign-up is one email: whoever wants another one signs up again. {@link $SubscribedPrice} is what a price drop is
 * compared with. While it is Verified, {@link $SendAttempts} and {@link $SendAfter} make sure that only one run sends it
 * ({@link StockAlertService::claim()}).
 *
 * @property string $Email
 * @property string $Type
 * @property string $Status
 * @property bool $Consent
 * @property ?string $ConsentAt
 * @property string $Source
 * @property float $SubscribedPrice
 * @property string $Token
 * @property ?string $ConfirmedAt
 * @property ?string $NotifiedAt
 * @property int $SendAttempts
 * @property ?string $SendAfter
 * @property bool $ConfirmedByMember
 * @property string $BuyableClass
 * @property int $BuyableID
 * @property int $MemberID
 * @method Member Member()
 */
class StockAlert extends DataObject
{
    public const TYPE_BACK_IN_STOCK = 'BackInStock';

    public const TYPE_PRICE_DROP = 'PriceDrop';

    public const STATUS_PENDING = 'Pending';

    public const STATUS_VERIFIED = 'Verified';

    public const STATUS_NOTIFIED = 'Notified';

    public const STATUS_EXPIRED = 'Expired';

    public const STATUS_UNSUBSCRIBED = 'Unsubscribed';

    public const STATUS_FAILED = 'Failed';

    private static string $table_name = 'SilverShop_StockAlert';

    private static string $singular_name = 'Stock alert';

    private static string $plural_name = 'Stock alerts';

    /**
     * Mask the subscriber's address (m•••@example.com) wherever it is shown back on a persistent panel (the member
     * "My alerts" account page). Privacy hardening: a shoulder-surfer or a shared screen never reveals the full
     * address, while the full value is still used internally for sending and dedupe. Default on.
     */
    private static bool $mask_displayed_email = true;

    private static array $db = [
        'Email' => 'Varchar(254)',
        'Type' => "Enum('BackInStock,PriceDrop','BackInStock')",
        'Status' => "Enum('Pending,Verified,Notified,Expired,Unsubscribed,Failed','Pending')",
        'Consent' => 'Boolean',
        'ConsentAt' => 'Datetime',
        'Source' => "Enum('pdp,sticky,account,api','pdp')",
        // ShopCurrency (not plain Currency, whose Nice() defaults to the $ symbol) so the subscribed-at price
        // renders in the shop's currency on the account panel, the PDP "Watching" row and the price-drop email.
        'SubscribedPrice' => ShopCurrency::class . '(19,4)',
        'Token' => 'Varchar(64)',
        'ConfirmedAt' => 'Datetime',
        'NotifiedAt' => 'Datetime',
        // How often sending was tried, and the moment before which nobody may try (again).
        'SendAttempts' => 'Int',
        'SendAfter' => 'Datetime',
        // The link in the email was opened while this member was logged in: the address is really theirs.
        'ConfirmedByMember' => 'Boolean',
        // Manual polymorph to the subject buyable (Variation or Product), as silvershop/stock does.
        'BuyableClass' => 'Varchar(255)',
        'BuyableID' => 'Int',
    ];

    private static array $has_one = [
        'Member' => Member::class,
    ];

    private static array $indexes = [
        'Token' => ['type' => 'unique', 'columns' => ['Token']],
        // "Who is waiting on this buyable" — the hot restock-dispatch lookup.
        'BuyableWaiting' => ['type' => 'index', 'columns' => ['BuyableClass', 'BuyableID', 'Type', 'Status']],
        'EmailStatus' => ['type' => 'index', 'columns' => ['Email', 'Status']],
    ];

    private static string $default_sort = 'Created DESC';

    private static array $summary_fields = [
        'Email' => 'Email',
        'BuyableSummary' => 'Product',
        'Type' => 'Type',
        'Status' => 'Status',
        'Created.Nice' => 'Subscribed',
        'NotifiedAt.Nice' => 'Notified',
    ];

    private static array $searchable_fields = [
        'Email',
        'Type',
        'Status',
    ];

    private static array $field_labels = [
        'Email' => 'Email address',
        'BuyableSummary' => 'Product',
        'ConsentAt' => 'Consent given at',
        'ConfirmedAt' => 'Confirmed at',
        'NotifiedAt' => 'Notified at',
        'SubscribedPrice' => 'Price at subscribe',
        'SendAttempts' => 'Times tried to send',
        'SendAfter' => 'Next try after',
        'ConfirmedByMember' => 'Address confirmed by the member',
    ];

    /**
     * Cache for the resolved buyable (false = looked up and not found, mirroring the stock model's idiom).
     *
     * @var Buyable|DataObject|false|null
     */
    protected $resolvedBuyable = null;

    /**
     * Whether the confirmation email for this sign-up could not be sent just now. Not stored.
     */
    protected bool $confirmationFailed = false;

    /**
     * The scan sends what the instant jobs missed and tries again what went wrong. Until 1.2.0 it stopped after one
     * round, so start it (again) on every build.
     */
    public function requireDefaultRecords(): void
    {
        parent::requireDefaultRecords();

        if (static::class === self::class && $this->startScan()) {
            DB::alteration_message('Stock alerts: repeating scan planned', 'created');
        }
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        if (!$this->Token) {
            $this->Token = bin2hex(random_bytes(16));
        }
        if (!$this->Status) {
            $this->Status = self::STATUS_PENDING;
        }
        $this->Email = trim(mb_strtolower((string) $this->Email));

        // On the list (again), also when somebody sets it in the CMS: a clean start.
        if ($this->Status === self::STATUS_VERIFIED && $this->isChanged('Status', self::CHANGE_VALUE)) {
            $this->NotifiedAt = null;
            $this->SendAttempts = 0;
            $this->SendAfter = null;
        }
    }

    protected function onAfterWrite(): void
    {
        parent::onAfterWrite();

        // Somebody is waiting: make sure the scan is there.
        if ($this->Status === self::STATUS_VERIFIED && $this->isChanged('Status', self::CHANGE_VALUE)) {
            $this->startScan();
        }
    }

    /**
     * Plan the scan unless it already is. Never in the way of a sign-up or a build.
     */
    protected function startScan(): bool
    {
        try {
            return ScanStockAlertsJob::scheduleNext();
        } catch (\Throwable $error) {
            StockAlertService::logError('The repeating scan could not be planned', $error);

            return false;
        }
    }

    /**
     * Resolve the subject buyable (Variation or Product) from the manual polymorph, exactly like
     * {@link \SilverShop\Stock\Model\ProductWarehouseStock::getBuyable()}. Returns null when it cannot be resolved.
     *
     * Typed mixed: the buyable's stock/variation methods (hasAvailableStock, isVariation, Product, Link) are reached
     * via hasMethod()/__call, so a concrete type would make static analysis miss them. Mirrors StorefrontStockExtension.
     *
     * @return mixed
     */
    public function getBuyable()
    {
        if ($this->resolvedBuyable === null) {
            $this->resolvedBuyable = false;
            if ($this->BuyableClass && $this->BuyableID && is_subclass_of($this->BuyableClass, DataObject::class)) {
                $class = Injector::inst()->get($this->BuyableClass, true);
                $record = $class::get()->byID((int) $this->BuyableID);
                if ($record && $record->exists()) {
                    $this->resolvedBuyable = $record;
                }
            }
        }

        return $this->resolvedBuyable ?: null;
    }

    /**
     * The owning product for this alert — the buyable itself when it is a Product, or the variation's Product.
     *
     * @return mixed
     */
    public function getProduct()
    {
        $buyable = $this->getBuyable();
        if (!$buyable) {
            return null;
        }
        // Detect a variation via instanceof (core Variation is always present) rather than silvershop/stock's
        // isVariation() helper, so a price-drop alert on a variation resolves its product without the stock module.
        if (class_exists(Variation::class) && $buyable instanceof Variation) {
            $product = $buyable->Product();

            return ($product && $product->exists()) ? $product : null;
        }

        return $buyable;
    }

    /**
     * Human title for the subject: the product, with what was chosen behind it when the buyable is a variation:
     * "T-shirt (Size:M, Colour:Red)", "Pottery class (Tue 12 Nov 2026, 19:00)". Empty when it no longer exists.
     */
    public function getBuyableTitle(): string
    {
        $buyable = $this->getBuyable();
        $product = $this->getProduct();
        $title = $buyable ? trim((string) $buyable->getTitle()) : '';
        $productTitle = $product ? trim((string) $product->getTitle()) : '';
        if ($productTitle === '' || $product === $buyable) {
            return $title;
        }
        if ($title === '') {
            return $productTitle;
        }

        // A shop can have put the product in the name of its variations (updateTitle).
        return str_contains($title, $productTitle) ? $title : sprintf('%s (%s)', $productTitle, $title);
    }

    /**
     * The address to show back on a persistent member panel — masked (m•••@example.com) when
     * {@link $mask_displayed_email} is on (default), the full address otherwise. The real {@link $Email} is always
     * used for sending and dedupe; this is display-only privacy hardening.
     */
    public function getDisplayEmail(): string
    {
        return (bool) static::config()->get('mask_displayed_email')
            ? $this->getMaskedEmail()
            : (string) $this->Email;
    }

    /**
     * This alert's address with the local part masked after its first character: m•••@example.com.
     */
    public function getMaskedEmail(): string
    {
        return self::maskEmail((string) $this->Email);
    }

    /**
     * Mask an email's local part to its first character (m•••@example.com). Static so the storefront/account panels
     * can reuse it for an address the viewer typed this session without a record.
     */
    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        $at = strpos($email, '@');
        if ($at === false || $at === 0) {
            return $email === '' ? '' : '•••';
        }

        return mb_substr($email, 0, 1) . '•••' . substr($email, $at);
    }

    /**
     * Admin grid label: product title, with the variation title appended when the subject is a variation.
     */
    public function getBuyableSummary(): string
    {
        $buyable = $this->getBuyable();
        if (!$buyable) {
            return _t(self::class . '.UnknownProduct', '(removed product)');
        }
        $product = $this->getProduct();
        if ($product && $product !== $buyable) {
            return sprintf('%s — %s', (string) $product->getTitle(), (string) $buyable->getTitle());
        }

        return (string) $buyable->getTitle();
    }

    /**
     * Absolute deep-link to the subject buyable's product page.
     */
    public function BuyableLink(): string
    {
        $product = $this->getProduct();
        if ($product && $product->hasMethod('AbsoluteLink')) {
            return (string) $product->AbsoluteLink();
        }
        $buyable = $this->getBuyable();
        if ($buyable && $buyable->hasMethod('Link')) {
            return Director::absoluteURL((string) $buyable->Link());
        }

        return Director::absoluteBaseURL();
    }

    /**
     * Absolute one-click URL that confirms (double-opt-in) this alert.
     */
    public function ConfirmLink(): string
    {
        return Director::absoluteURL('stock-alert/confirm/' . $this->Token);
    }

    /**
     * Absolute one-click URL that unsubscribes this alert. The account page shows it too, so it doesn't have the token:
     * with that, a member could confirm an address without being able to read its email.
     */
    public function UnsubscribeLink(): string
    {
        return Director::absoluteURL('stock-alert/unsubscribe/' . $this->getUnsubscribeKey());
    }

    /**
     * The key in {@see UnsubscribeLink()}: the number of the alert and a code made from its token, which can't be
     * turned back into it.
     */
    public function getUnsubscribeKey(): string
    {
        return $this->ID . '-' . substr(hash('sha256', 'unsubscribe:' . $this->Token), 0, 32);
    }

    public function isConfirmationFailed(): bool
    {
        return $this->confirmationFailed;
    }

    public function setConfirmationFailed(bool $failed): static
    {
        $this->confirmationFailed = $failed;

        return $this;
    }

    /**
     * Whether the alert is still waiting to fire (armed or awaiting confirmation).
     */
    public function isActive(): bool
    {
        return in_array($this->Status, [self::STATUS_PENDING, self::STATUS_VERIFIED], true);
    }

    public function isPriceDrop(): bool
    {
        return $this->Type === self::TYPE_PRICE_DROP;
    }

    public function isBackInStock(): bool
    {
        return $this->Type === self::TYPE_BACK_IN_STOCK;
    }

    /**
     * Translated human label for the alert kind — for the account "My alerts" list and the CMS grid.
     */
    public function getTypeNice(): string
    {
        return $this->isPriceDrop()
            ? _t(self::class . '.TypePriceDrop', 'Price-drop alert')
            : _t(self::class . '.TypeBackInStock', 'Back-in-stock alert');
    }

    /**
     * Translated human label for the lifecycle state — for the account list and the CMS grid.
     */
    public function getStatusNice(): string
    {
        return match ($this->Status) {
            self::STATUS_PENDING => _t(self::class . '.StatusPending', 'Awaiting confirmation'),
            self::STATUS_VERIFIED => $this->isPriceDrop()
                ? _t(self::class . '.StatusWatching', 'Watching')
                : _t(self::class . '.StatusWaiting', 'Waiting'),
            self::STATUS_NOTIFIED => _t(self::class . '.StatusNotified', 'Notified'),
            self::STATUS_EXPIRED => _t(self::class . '.StatusExpired', 'Expired'),
            self::STATUS_UNSUBSCRIBED => _t(self::class . '.StatusUnsubscribed', 'Unsubscribed'),
            self::STATUS_FAILED => _t(self::class . '.StatusFailed', 'Could not be sent'),
            default => (string) $this->Status,
        };
    }

    /**
     * Confirm (double-opt-in): arm the alert and stamp the consent / confirm timestamps when first set.
     */
    public function confirm(): void
    {
        $now = DBDatetime::now()->getValue();
        $this->Status = self::STATUS_VERIFIED;
        $this->Consent = true;
        if (!$this->ConsentAt) {
            $this->ConsentAt = $now;
        }
        if (!$this->ConfirmedAt) {
            $this->ConfirmedAt = $now;
        }
    }

    /**
     * Mark the one-shot notification sent: only after the mail server took the email.
     */
    public function markNotified(): void
    {
        $this->Status = self::STATUS_NOTIFIED;
        $this->NotifiedAt = DBDatetime::now()->getValue();
        $this->SendAfter = null;
    }

    /**
     * Put an alert that already fired back on the list, so the next restock (or price drop) notifies once more. Used by
     * the auto re-arm (off by default) and by `SendStockAlertsTask --resend-since`.
     */
    public function rearm(): void
    {
        $this->Status = self::STATUS_VERIFIED;
        $this->NotifiedAt = null;
        $this->SendAttempts = 0;
        $this->SendAfter = null;
    }

    /**
     * Every try to send it went wrong.
     */
    public function markFailed(): void
    {
        $this->Status = self::STATUS_FAILED;
        $this->SendAfter = null;
    }

    public function markUnsubscribed(): void
    {
        $this->Status = self::STATUS_UNSUBSCRIBED;
    }

    public function markExpired(): void
    {
        $this->Status = self::STATUS_EXPIRED;
    }

    public function canView($member = null): bool
    {
        return $this->canModerate($member);
    }

    public function canEdit($member = null): bool
    {
        return $this->canModerate($member);
    }

    public function canCreate($member = null, $context = []): bool
    {
        return $this->canModerate($member);
    }

    public function canDelete($member = null): bool
    {
        return $this->canModerate($member);
    }

    public function canModerate($member = null): bool
    {
        return Permission::check('CMS_ACCESS_SilverShop\StockAlerts\Admin\StockAlertsAdmin', 'any', $member)
            || Permission::check('ADMIN', 'any', $member);
    }
}
