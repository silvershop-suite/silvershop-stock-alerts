<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Task;

use SilverShop\StockAlerts\Job\ScanStockAlertsJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * CLI runner / backstop for back-in-stock alerts — the same scan the recurring {@link ScanStockAlertsJob} performs,
 * runnable from cron without a job worker. Dry-run by default (lists what is waiting); pass --run to actually
 * re-check availability and send. --schedule (re-)arms the recurring scan job. --resend-since puts alerts back on the
 * list whose email never arrived. Mirrors silvershop-suite/reviews' SendReviewInvitationsTask.
 *
 * `sake tasks:SendStockAlertsTask`, /dev/tasks/SendStockAlertsTask; {@link SendStockAlertsTaskOldName} has the name up
 * to 1.2.0.
 */
class SendStockAlertsTask extends BuildTask
{
    protected static string $commandName = 'SendStockAlertsTask';

    protected string $title = 'Send stock alerts';

    protected static string $description =
        'Re-checks buyables with waiting back-in-stock alerts and sends the one-shot emails. Dry-run unless --run.';

    public function getOptions(): array
    {
        return [
            new InputOption('run', null, InputOption::VALUE_NONE, 'Actually send alerts (otherwise just list what is waiting).'),
            new InputOption('schedule', null, InputOption::VALUE_NONE, 'Queue the recurring scan job if it is not already scheduled.'),
            new InputOption(
                'resend-since',
                null,
                InputOption::VALUE_REQUIRED,
                'Put alerts back on the list that were marked as sent, or given up, since this date (2026-12-31). '
                . 'Lists them, unless --run.'
            ),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        // Make request-dependent sellingPrice() extensions (e.g. member pricing) safe to call from the CLI.
        StockAlertService::ensureRequest();

        $service = StockAlertService::create();

        if ($input->getOption('schedule')) {
            $output->writeln(ScanStockAlertsJob::scheduleNext()
                ? 'Recurring scan job scheduled.'
                : 'The recurring scan job was already scheduled (or alerts are turned off).');
        }

        $since = (string) $input->getOption('resend-since');
        if ($since !== '') {
            $time = strtotime($since);
            if ($time === false) {
                $output->writeln('<error>resend-since must be a date, such as 2026-12-31</>');

                return Command::INVALID;
            }
            $this->resend($service->alertsToResend(date('Y-m-d H:i:s', $time)), (bool) $input->getOption('run'), $output);
        }

        if (!$input->getOption('run')) {
            $waiting = StockAlert::get()->filter([
                'Type' => StockAlert::TYPE_BACK_IN_STOCK,
                'Status' => StockAlert::STATUS_VERIFIED,
            ]);
            $output->writeln('Dry run — ' . $waiting->count() . ' armed back-in-stock alert(s) waiting:');
            $seen = [];
            foreach ($waiting as $alert) {
                $key = $alert->BuyableClass . '|' . $alert->BuyableID;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $buyable = $alert->getBuyable();
                $available = ($buyable && $buyable->hasMethod('hasAvailableStock') && $buyable->hasAvailableStock())
                    ? 'available now'
                    : 'still out';
                $output->writeln(sprintf('  %s — %s', $alert->getBuyableSummary(), $available));
            }

            $watching = StockAlert::get()->filter([
                'Type' => StockAlert::TYPE_PRICE_DROP,
                'Status' => StockAlert::STATUS_VERIFIED,
            ]);
            $output->writeln($watching->count() . ' armed price-drop alert(s) watching:');
            $seenPrice = [];
            foreach ($watching as $alert) {
                $key = $alert->BuyableClass . '|' . $alert->BuyableID;
                if (isset($seenPrice[$key])) {
                    continue;
                }
                $seenPrice[$key] = true;
                $buyable = $alert->getBuyable();
                $now = ($buyable && $buyable->hasMethod('sellingPrice'))
                    ? number_format((float) $buyable->sellingPrice(), 2)
                    : '?';
                $output->writeln(sprintf('  %s — now %s (watched below %s)', $alert->getBuyableSummary(), $now, number_format((float) $alert->SubscribedPrice, 2)));
            }
            $output->writeln('Pass --run to re-check and send.');

            return Command::SUCCESS;
        }

        $result = $service->scanAndNotify();
        $output->writeln(sprintf(
            'Checked %d buyable(s); sent %d back-in-stock + %d price-drop email(s); expired %d stale alert(s).',
            (int) $result['checked'],
            (int) $result['notified'],
            (int) $result['priceDropNotified'],
            (int) $result['expired']
        ));
        if ($result['failed']) {
            $output->writeln(sprintf(
                '%d email(s) could not be sent, see the log. Each one is tried %d times in all.',
                (int) $result['failed'],
                (int) StockAlertService::config()->get('max_send_attempts')
            ));
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<StockAlert> $alerts
     */
    private function resend(array $alerts, bool $isForReal, PolyOutput $output): void
    {
        $output->writeln(sprintf(
            $isForReal ? '%d alert(s) back on the list:' : '%d alert(s) to put back on the list:',
            count($alerts)
        ));
        foreach ($alerts as $alert) {
            $output->writeln(sprintf(
                '  #%d %s, %s, %s',
                $alert->ID,
                $alert->getMaskedEmail(),
                $alert->getBuyableSummary(),
                $alert->NotifiedAt ?: $alert->Status
            ));
            if ($isForReal) {
                $alert->rearm();
                $alert->write();
            }
        }
    }
}
