<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Service;

use SilverShop\Page\Product;
use SilverShop\StockAlerts\Job\NotifyBackInStockJob;
use SilverShop\StockAlerts\Job\NotifyPriceDropJob;
use SilverShop\StockAlerts\Job\ScanStockAlertsJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverShop\StockAlerts\Tests\Support\ShopFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * From the restock to the email: in the queue, from the command line, and with a mail server that doesn't work.
 */
class SendingTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    public function testTheQueueSendsWithoutARequest(): void
    {
        $product = $this->product('Mug');
        $alert = $this->waiting($product, 'queue@example.com');

        StockAlertService::create()->enqueueBackInStock($product);
        $this->assertCount(1, $this->jobs(NotifyBackInStockJob::class));
        $this->runQueue();

        $this->assertEmailSent('queue@example.com', null, 'Mug is back in stock');
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($alert)->Status);
        $this->assertSame('2026-12-10 12:00:00', $this->again($alert)->NotifiedAt);
        $this->assertCount(1, $this->jobs(NotifyBackInStockJob::class, QueuedJob::STATUS_COMPLETE));
        $this->assertSame([], $this->log->errors);
    }

    public function testARestockOfAVariationReachesEverybodyWhoWaits(): void
    {
        $product = $this->product('T-shirt');
        $variation = $this->variation($product, ['Size' => 'M']);
        $this->setStock($variation, 0);
        $this->waiting($variation, 'variation@example.com');
        $this->waiting($product, 'product@example.com');

        $this->setStock($variation, 5);
        $this->runQueue();

        $this->assertEmailSent('variation@example.com', null, 'T-shirt (Size:M) is back in stock');
        $this->assertEmailSent('product@example.com', null, 'T-shirt is back in stock');
    }

    public function testAPriceOfAnotherModuleIsAskedWithoutARequest(): void
    {
        $class = 'SilverShop\Discounts\Model\SpecificPrice';
        if (!class_exists($class)) {
            $this->markTestSkipped('silvershop/discounts is not installed.');
        }
        Product::add_extension('SilverShop\Discounts\Extensions\SpecificPricingExtension');
        $product = $this->product('Mug', 10.0);
        $this->waiting($product, 'drop@example.com', StockAlert::TYPE_PRICE_DROP);
        $price = $class::create();
        $price->Price = 8;
        $price->ProductID = $product->ID;
        $price->write();

        NotifyPriceDropJob::enqueue($product);
        $this->runQueue();

        $this->assertEmailSent('drop@example.com', null, 'The price dropped on Mug');
        $this->assertStringContainsString(
            '8.00',
            $this->findEmail('drop@example.com')['PlainContent']
        );
    }

    public function testPublishingALowerPricePlansTheEmail(): void
    {
        $product = $this->product('Mug', 10.0);
        $this->waiting($product, 'publish@example.com', StockAlert::TYPE_PRICE_DROP);

        $this->onDraft(function () use ($product): void {
            $product->BasePrice = 7;
            $product->write();
            $this->assertCount(0, $this->jobs(NotifyPriceDropJob::class), 'Not for a draft.');
            $product->publishSingle();
        });
        $this->assertCount(1, $this->jobs(NotifyPriceDropJob::class));
        $this->runQueue();
        $this->assertEmailSent('publish@example.com');
    }

    public function testAnImportFromTheCommandLineSeesThePriceDrop(): void
    {
        $product = $this->product('Mug', 10.0);
        $this->waiting($product, 'import@example.com', StockAlert::TYPE_PRICE_DROP);

        $this->onCommandLine(fn () => $this->onDraft(static function () use ($product): void {
            $product->BasePrice = 7;
            $product->write();
            $product->publishSingle();
        }));

        $this->assertSame([], $this->log->errors);
        $this->assertCount(1, $this->jobs(NotifyPriceDropJob::class));
    }

    public function testAFailedEmailIsLoggedAndTriedAgain(): void
    {
        $product = $this->product();
        $alert = $this->waiting($product, 'retry@example.com');

        $mailer = $this->breakMail();
        $service = StockAlertService::create();
        $this->assertSame(0, $service->notifyBackInStock($product));

        $alert = $this->again($alert);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $alert->Status, 'Not sent is not notified.');
        $this->assertNull($alert->NotifiedAt);
        $this->assertSame(1, $service->getFailedCount());
        $this->assertSame(1, (int) $alert->SendAttempts);
        $this->assertSame('2026-12-10 12:15:00', $alert->SendAfter);
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString(
            "alert #{$alert->ID} could not be sent: Connection refused",
            $this->log->errors[0]
        );
        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class), 'Something comes back for it.');

        // Not at once.
        $service->notifyBackInStock($product);
        $this->assertSame(1, $mailer->tries);

        $this->repairMail();
        DBDatetime::set_mock_now('2026-12-10 12:15:00');
        $this->assertSame(1, StockAlertService::create()->notifyBackInStock($product));
        $this->assertEmailSent('retry@example.com');
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($alert)->Status);
        $this->assertNull($this->again($alert)->SendAfter);
    }

    public function testItGivesUpAfterFiveTries(): void
    {
        $product = $this->product();
        $alert = $this->waiting($product, 'never@example.com');
        $mailer = $this->breakMail();

        $next = [];
        for ($try = 1; $try <= 7; $try++) {
            StockAlertService::create()->notifyBackInStock($product);
            $after = $this->again($alert)->SendAfter;
            $next[] = $after;
            DBDatetime::set_mock_now($after ?: '2026-12-31 12:00:00');
        }

        $this->assertSame(5, $mailer->tries);
        $this->assertSame([
            '2026-12-10 12:15:00',
            '2026-12-10 13:00:00',
            '2026-12-10 15:15:00',
            '2026-12-10 22:00:00',
            null,
            null,
            null,
        ], $next);
        $this->assertSame(StockAlert::STATUS_FAILED, $this->again($alert)->Status);
        $this->assertStringContainsString('given up after 5 tries', end($this->log->errors));

        // In the CMS it can be put back on the list.
        $alert = $this->again($alert);
        $alert->Status = StockAlert::STATUS_VERIFIED;
        $alert->write();
        $this->repairMail();
        $this->assertSame(1, StockAlertService::create()->notifyBackInStock($product));
    }

    public function testOneBadAddressDoesNotStopTheOthers(): void
    {
        $product = $this->product();
        $first = $this->waiting($product, 'first@example.com');
        $bad = $this->waiting($product, 'bad@example.com');
        $last = $this->waiting($product, 'last@example.com');

        $this->breakMail('bad@example.com');
        $this->assertSame(2, StockAlertService::create()->notifyBackInStock($product));

        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($first)->Status);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($bad)->Status);
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($last)->Status);
    }

    public function testOneBadProductDoesNotStopTheScan(): void
    {
        $bad = $this->product('Bad', 10.0);
        $good = $this->product('Good', 10.0);
        $this->waiting($good, 'good@example.com', StockAlert::TYPE_PRICE_DROP);
        $this->waiting($bad, 'bad@example.com', StockAlert::TYPE_PRICE_DROP);
        $this->onDraft(static function () use ($good): void {
            $good->BasePrice = 5;
            $good->write();
            $good->publishSingle();
        });

        BrokenPriceExtension::$brokenID = (int) $bad->ID;
        $bad::add_extension(BrokenPriceExtension::class);
        try {
            $result = StockAlertService::create()->scanAndNotify();
        } finally {
            $bad::remove_extension(BrokenPriceExtension::class);
        }

        $this->assertSame(1, $result['priceDropNotified']);
        $this->assertEmailSent('good@example.com');
        $this->assertStringContainsString('This price is broken', implode("\n", $this->log->errors));
    }

    public function testAnotherRunDuringSendingLeavesItAlone(): void
    {
        $product = $this->product();
        $alert = $this->waiting($product, 'once@example.com');

        $mailer = $this->breakMail('nobody@example.com');
        $mailer->during = function () use ($product): void {
            $this->assertSame(0, StockAlertService::create()->notifyBackInStock($product));
            $this->assertSame(0, StockAlertService::create()->scanAndNotify()['notified']);
        };
        $this->assertSame(1, StockAlertService::create()->notifyBackInStock($product));

        $this->assertSame(1, $mailer->tries);
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($alert)->Status);
    }

    public function testOfTwoRunsThatSawTheSameAlertOnlyOneGetsIt(): void
    {
        $alert = $this->waiting($this->product(), 'race@example.com');
        $seenByOne = $this->again($alert);
        $seenByTwo = $this->again($alert);

        $service = ClaimProbe::create();
        $this->assertSame((int) $alert->ID, (int) $service->probe($seenByOne)?->ID);
        $this->assertNull($service->probe($seenByTwo));
        $this->assertSame(1, (int) $this->again($alert)->SendAttempts);

        // Stopped by the customer between reading and claiming.
        $other = $this->waiting($this->product(), 'stopped@example.com');
        $seen = $this->again($other);
        $service->unsubscribeByToken($other->getUnsubscribeKey());
        $this->assertNull($service->probe($seen));
    }

    public function testARunThatDiedGivesItBack(): void
    {
        $product = $this->product();
        $alert = $this->waiting($product, 'died@example.com');
        $this->assertNotNull(ClaimProbe::create()->probe($this->again($alert)));

        DBDatetime::set_mock_now('2026-12-10 12:29:59');
        $this->assertSame(0, StockAlertService::create()->notifyBackInStock($product));
        DBDatetime::set_mock_now('2026-12-10 12:30:00');
        $this->assertSame(1, StockAlertService::create()->notifyBackInStock($product));
        $this->assertEmailSent('died@example.com');
    }

    public function testARunThatDiedAtTheLastTryIsGivenUp(): void
    {
        Config::modify()->set(StockAlertService::class, 'max_send_attempts', 1);
        $product = $this->product();
        $alert = $this->waiting($product, 'last@example.com');
        $this->assertNotNull(ClaimProbe::create()->probe($this->again($alert)));

        DBDatetime::set_mock_now('2026-12-10 12:30:00');
        $this->assertSame(0, StockAlertService::create()->notifyBackInStock($product));
        $this->assertSame(StockAlert::STATUS_FAILED, $this->again($alert)->Status);
    }

    public function testWhatWasSentIsNotSentAgainWhenSavingGoesWrong(): void
    {
        $product = $this->product();
        $alert = $this->waiting($product, 'saving@example.com');

        StockAlert::add_extension(RefuseNotifiedExtension::class);
        try {
            $this->assertSame(1, StockAlertService::create()->notifyBackInStock($product));
        } finally {
            StockAlert::remove_extension(RefuseNotifiedExtension::class);
        }

        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($alert)->Status);
        $this->assertSame('2026-12-10 12:00:00', $this->again($alert)->NotifiedAt);
        $this->assertStringContainsString('saving that went wrong', implode("\n", $this->log->errors));
    }

    public function testSoldOutAgainBeforeTheQueueGetsToIt(): void
    {
        $product = $this->product();
        $this->setStock($product, 0);
        $alert = $this->waiting($product, 'late@example.com');

        $this->setStock($product, 1);
        $this->setStock($product, 0);
        $this->runQueue();
        $this->assertNull($this->findEmail('late@example.com'));
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($alert)->Status);

        $this->setStock($product, 1);
        $this->runQueue();
        $this->assertEmailSent('late@example.com');
    }

    public function testOneSignUpIsOneEmail(): void
    {
        $product = $this->product();
        $this->setStock($product, 0);
        $alert = $this->waiting($product, 'one@example.com');
        $this->setStock($product, 5);
        $this->runQueue();
        $this->assertEmailSent('one@example.com');

        $this->clearEmails();
        DBDatetime::set_mock_now('2026-12-20 12:00:00');
        $this->setStock($product, 0);
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($alert)->Status);
        $this->setStock($product, 5);
        $this->runQueue();
        $this->assertNull($this->findEmail('one@example.com'), 'No second email for the same sign-up.');

        // Signing up again is another one.
        $this->setStock($product, 0);
        $this->assertNotSame((int) $alert->ID, (int) $this->waiting($product, 'one@example.com')->ID);
        $this->setStock($product, 5);
        $this->runQueue();
        $this->assertEmailSent('one@example.com');
    }

    public function testWhoDoesNotQualifyIsNotInTheWayOfWhoDoes(): void
    {
        Config::modify()->set(StockAlertService::class, 'max_per_run', 2);
        Config::modify()->set(StockAlertService::class, 'price_drop_min_absolute', 3);
        $product = $this->product('Mug', 10.0);
        $this->waiting($product, 'old@example.com', StockAlert::TYPE_PRICE_DROP);
        DBDatetime::set_mock_now('2026-12-10 13:00:00');
        foreach ([8.0, 8.5, 9.0] as $number => $price) {
            $alert = $this->waiting($product, "new$number@example.com", StockAlert::TYPE_PRICE_DROP);
            $alert->SubscribedPrice = $price;
            $alert->write();
        }
        $this->onDraft(static function () use ($product): void {
            $product->BasePrice = 7;
            $product->write();
            $product->publishSingle();
        });

        $this->assertSame(1, StockAlertService::create()->notifyPriceDrop($product));
        $this->assertEmailSent('old@example.com');
    }

    public function testTheScanSendsWhatWasTooMuchForOneRun(): void
    {
        Config::modify()->set(StockAlertService::class, 'max_per_run', 2);
        $product = $this->product();
        $this->setStock($product, 0);
        for ($number = 0; $number < 3; $number++) {
            $this->waiting($product, "customer$number@example.com");
        }
        $this->setStock($product, 5);
        $this->runQueue();
        $this->assertSame(2, StockAlert::get()->filter('Status', StockAlert::STATUS_NOTIFIED)->count());

        DBDatetime::set_mock_now('2026-12-10 12:31:00');
        $this->runQueue();
        $this->assertSame(3, StockAlert::get()->filter('Status', StockAlert::STATUS_NOTIFIED)->count());
    }

    public function testAnEmailIsAboutTheLiveSite(): void
    {
        $product = $this->product('Mug', 10.0);
        $this->waiting($product, 'draft@example.com', StockAlert::TYPE_PRICE_DROP);

        // A task in the browser works with drafts.
        $this->onDraft(function () use ($product): void {
            $product->BasePrice = 1;
            $product->Title = 'Not public yet';
            $product->write();
            StockAlertService::create()->scanAndNotify();
            $this->assertNull($this->findEmail('draft@example.com'), 'That price is not public.');

            $product->BasePrice = 5;
            $product->Title = 'Mug';
            $product->write();
            $product->publishSingle();
            StockAlertService::create()->scanAndNotify();
            $this->assertSame(Versioned::DRAFT, Versioned::get_stage());
        });

        $this->assertStringNotContainsString('stage=', $this->findEmail('draft@example.com')['Content']);
    }

    public function testNothingIsSentAboutSomethingThatIsGone(): void
    {
        $product = $this->product('T-shirt');
        $variation = $this->variation($product, ['Size' => 'M']);
        $alert = $this->waiting($variation, 'gone@example.com');
        $this->onDraft(static fn () => $product->doUnpublish());

        $this->assertSame(0, StockAlertService::create()->notifyBackInStock($variation));
        $this->assertNull($this->findEmail('gone@example.com'));
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($alert)->Status, 'It can come back.');
        $this->assertSame(0, (int) $this->again($alert)->SendAttempts);
    }

    public function testAConfirmationEmailThatFailsIsLogged(): void
    {
        $product = $this->product();
        $this->breakMail();
        $alert = StockAlertService::create()->subscribe($product, 'confirm@example.com');

        $this->assertStringContainsString('Connection refused', implode("\n", $this->log->errors));
        $this->assertTrue($alert->isConfirmationFailed());

        // Trying again sends it.
        $this->repairMail();
        $again = StockAlertService::create()->subscribe($product, 'confirm@example.com');
        $this->assertSame((int) $alert->ID, (int) $again->ID);
        $this->assertFalse($again->isConfirmationFailed());
        $this->assertEmailSent('confirm@example.com');
    }

    public function testSigningUpWithoutARequest(): void
    {
        $product = $this->product();
        $this->onCommandLine(static fn () => StockAlertService::create()->subscribe($product, 'api@example.com'));

        $this->assertEmailSent('api@example.com');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }
}

/**
 * Shows how an alert is claimed.
 */
class ClaimProbe extends StockAlertService implements TestOnly
{
    public function probe(StockAlert $alert): ?StockAlert
    {
        return $this->claim($alert);
    }
}

class RefuseNotifiedExtension extends Extension implements TestOnly
{
    public function onBeforeWrite(): void
    {
        if ($this->getOwner()->Status === StockAlert::STATUS_NOTIFIED) {
            throw new \LogicException('Refused');
        }
    }
}

class BrokenPriceExtension extends Extension implements TestOnly
{
    public static int $brokenID = 0;

    public function updateSellingPrice(): void
    {
        if ((int) $this->getOwner()->ID === self::$brokenID) {
            throw new \LogicException('This price is broken');
        }
    }
}
