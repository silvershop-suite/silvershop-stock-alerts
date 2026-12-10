<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Job;

use SilverShop\StockAlerts\Service\StockAlertService;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Recurring safety-net scan — the backstop for any restock the write-hook missed (bulk imports, direct SQL, seeded
 * stock), and for emails that could not be sent the first time. Re-checks every buyable with Verified waiters against
 * hasAvailableStock(), dispatches the matches and prunes expired Pending rows. One scan is planned at a time,
 * `scan_interval_mins` after the last one started.
 *
 * Strictly better than Magento's pure cron-scan: the instant {@link NotifyBackInStockJob} handles the common case,
 * this only sweeps up the stragglers. Nobody has to start it: that happens on a database build, and again whenever
 * somebody gets on the list ({@link \SilverShop\StockAlerts\Model\StockAlert}), should it ever be gone.
 */
class ScanStockAlertsJob extends AbstractQueuedJob
{
    use Configurable;

    /**
     * Minutes between scan runs (the job re-queues itself this far in the future).
     */
    private static int $scan_interval_mins = 30;

    /**
     * Finished scans are kept this long in the list of jobs. At one every half hour it would be endless otherwise.
     */
    private const KEEP_DAYS = 7;

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Scan for back-in-stock alerts to send');
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $this->currentStep++;

        // The next one first: then it is there whatever happens to this one.
        if (self::isEnabled() && !self::isWaiting()) {
            self::queueNext();
        }

        $result = StockAlertService::create()->scanAndNotify();

        $this->addMessage(sprintf(
            'Scanned %d buyable(s), sent %d back-in-stock and %d price-drop email(s), %d failed, '
            . 'expired %d stale alert(s)',
            (int) $result['checked'],
            (int) $result['notified'],
            (int) $result['priceDropNotified'],
            (int) $result['failed'],
            (int) $result['expired']
        ), $result['failed'] ? 'WARNING' : 'INFO');
        self::cleanUp();
        $this->isComplete = true;
    }

    private static function cleanUp(): void
    {
        $finished = QueuedJobDescriptor::get()->filter([
            'Implementation' => self::class,
            'JobStatus' => QueuedJob::STATUS_COMPLETE,
            'JobFinished:LessThan' => date(
                'Y-m-d H:i:s',
                strtotime('-' . self::KEEP_DAYS . ' days', strtotime(DBDatetime::now()->getValue()))
            ),
        ]);
        foreach ($finished->limit(100)->toArray() as $job) {
            $job->delete();
        }
    }

    /**
     * Schedule the next scan `scan_interval_mins` from now, unless one is already waiting (also when somebody paused it
     * in the CMS) or there is nothing to scan for. Returns whether it did.
     */
    public static function scheduleNext(): bool
    {
        if (!self::isEnabled() || self::isWaiting(QueuedJob::STATUS_PAUSED)) {
            return false;
        }
        self::queueNext();

        return true;
    }

    private static function isEnabled(): bool
    {
        $config = StockAlertService::config();

        return (bool) $config->get('back_in_stock_enabled') || (bool) $config->get('price_drop_enabled');
    }

    private static function queueNext(): void
    {
        $mins = max(1, (int) static::config()->get('scan_interval_mins'));
        $startAfter = date('Y-m-d H:i:s', strtotime('+' . $mins . ' minutes', strtotime(DBDatetime::now()->getValue())));

        // As nobody: it is for all customers, not for the one whose sign-up planned it.
        QueuedJobService::singleton()->queueJob(new ScanStockAlertsJob(), $startAfter, 0);
    }

    /**
     * Whether a scan is still to come. One that is running doesn't count: it has planned the next one itself, and while
     * it does that it would only see itself.
     */
    private static function isWaiting(string ...$orStatus): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [QueuedJob::STATUS_NEW, QueuedJob::STATUS_INIT, QueuedJob::STATUS_WAIT, ...$orStatus],
            ])
            ->exists();
    }

    /**
     * Whether a scan job is already queued or running (so we never pile up duplicates).
     */
    public static function isScheduled(): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [
                    QueuedJob::STATUS_NEW,
                    QueuedJob::STATUS_INIT,
                    QueuedJob::STATUS_RUN,
                    QueuedJob::STATUS_WAIT,
                    QueuedJob::STATUS_PAUSED,
                ],
            ])
            ->exists();
    }
}
