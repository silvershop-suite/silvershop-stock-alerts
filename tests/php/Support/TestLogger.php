<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Support;

use Psr\Log\AbstractLogger;
use SilverStripe\Dev\TestOnly;

class TestLogger extends AbstractLogger implements TestOnly
{
    /**
     * @var list<string>
     */
    public array $errors = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($level === 'error') {
            $this->errors[] = (string) $message;
        }
    }
}
