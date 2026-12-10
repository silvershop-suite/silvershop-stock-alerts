<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Job;

use SilverShop\StockAlerts\Job\ScanStockAlertsJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverShop\StockAlerts\Tests\Support\ShopFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * The scan repeats itself, whatever happens, and there is never more than one to come.
 */
class ScanStockAlertsJobTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testItKeepsRepeating(): void
    {
        ScanStockAlertsJob::scheduleNext();
        $expected = [];
        foreach (['12:30', '13:01', '13:32', '14:03'] as $round => $time) {
            $expected[] = $round;
            $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class), "One to come before round $round.");
            DBDatetime::set_mock_now("2026-12-10 $time:30");
            $this->runQueue();
            $this->assertCount(count($expected), $this->jobs(ScanStockAlertsJob::class, QueuedJob::STATUS_COMPLETE));
        }

        $next = $this->jobs(ScanStockAlertsJob::class);
        $this->assertCount(1, $next);
        $this->assertSame('2026-12-10 14:33:30', $next[0]->StartAfter);
    }

    public function testFinishedScansDoNotPileUp(): void
    {
        ScanStockAlertsJob::scheduleNext();
        foreach (['2026-12-11', '2026-12-12', '2026-12-18', '2026-12-30'] as $date) {
            DBDatetime::set_mock_now("$date 13:00:00");
            $this->runQueue();
            DBDatetime::set_mock_now("$date 13:10:00");
        }

        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class, QueuedJob::STATUS_COMPLETE));
        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class));
    }

    public function testItGoesOnAfterOneThatBroke(): void
    {
        Injector::inst()->load([StockAlertService::class => ['class' => BrokenScanService::class]]);
        ScanStockAlertsJob::scheduleNext();
        DBDatetime::set_mock_now('2026-12-10 12:31:00');
        $job = $this->jobs(ScanStockAlertsJob::class)[0];
        $this->assertInstanceOf(BrokenScanService::class, StockAlertService::create());
        $this->runQueue();

        $this->assertNotSame(QueuedJob::STATUS_COMPLETE, QueuedJobDescriptor::get()->byID($job->ID)->JobStatus);
        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class));
    }

    public function testTwoAtOnceBecomeOneAgain(): void
    {
        // Planned by two visitors at the same moment.
        ScanStockAlertsJob::scheduleNext();
        $twin = QueuedJobDescriptor::get()->filter('Implementation', ScanStockAlertsJob::class)->first()->duplicate();
        $this->assertTrue($twin->exists());
        $this->assertCount(2, $this->jobs(ScanStockAlertsJob::class));

        DBDatetime::set_mock_now('2026-12-10 12:31:00');
        $this->runQueue();
        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class));
    }

    public function testItStartsAgainWhenSomebodyGetsOnTheList(): void
    {
        $product = $this->product();
        StockAlertService::create()->subscribe($product, 'pending@example.com');
        $this->assertCount(0, $this->jobs(ScanStockAlertsJob::class), 'Nobody is waiting yet.');

        $this->waiting($product, 'one@example.com');
        $this->waiting($product, 'two@example.com');
        $jobs = $this->jobs(ScanStockAlertsJob::class);
        $this->assertCount(1, $jobs);
        $this->assertSame(0, (int) $jobs[0]->RunAsID, 'Not as the one who signed up.');
    }

    public function testItStartsAgainOnABuild(): void
    {
        ob_start();
        StockAlert::singleton()->requireDefaultRecords();
        StockAlert::singleton()->requireDefaultRecords();
        ob_end_clean();

        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class));
    }

    public function testItStaysPausedWhenSomebodyPausedIt(): void
    {
        ScanStockAlertsJob::scheduleNext();
        $this->jobs(ScanStockAlertsJob::class)[0]->pause(true);
        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class, QueuedJob::STATUS_PAUSED));

        $this->assertFalse(ScanStockAlertsJob::scheduleNext());
        $this->assertCount(0, $this->jobs(ScanStockAlertsJob::class));
    }

    public function testNotWhenAlertsAreOff(): void
    {
        Config::modify()->set(StockAlertService::class, 'back_in_stock_enabled', false);
        Config::modify()->set(StockAlertService::class, 'price_drop_enabled', false);

        $this->assertFalse(ScanStockAlertsJob::scheduleNext());
        $this->assertCount(0, $this->jobs(ScanStockAlertsJob::class));
    }
}

class BrokenScanService extends StockAlertService implements TestOnly
{
    public function scanAndNotify(): array
    {
        throw new \LogicException('This scan is broken');
    }
}
