<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Task;

/**
 * {@link SendStockAlertsTask} under the name it had up to 1.2.0, when it was made from the class name. For cron jobs and
 * bookmarks with that address.
 */
class SendStockAlertsTaskOldName extends SendStockAlertsTask
{
    protected static string $commandName = 'SilverShop-StockAlerts-Task-SendStockAlertsTask';

    protected string $title = 'Send stock alerts (old name)';

    protected static string $description = 'The same as SendStockAlertsTask. Use that one.';
}
