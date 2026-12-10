<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Task;

use SilverShop\StockAlerts\Job\ScanStockAlertsJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverShop\StockAlerts\Task\SendStockAlertsTask;
use SilverShop\StockAlerts\Tests\Support\ShopFixtures;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TaskRunner;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

class SendStockAlertsTaskTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
    }

    public function testItHasTheNameInTheReadmeAndTheOldOne(): void
    {
        $tasks = TaskRunner::singleton()->getTaskList();

        $this->assertSame(SendStockAlertsTask::class, $tasks['tasks:SendStockAlertsTask'] ?? null);
        $this->assertTrue(is_a(
            (string) ($tasks['tasks:SilverShop-StockAlerts-Task-SendStockAlertsTask'] ?? ''),
            SendStockAlertsTask::class,
            true
        ));
    }

    public function testItOnlySendsWithRun(): void
    {
        $product = $this->product('Mug');
        $this->setStock($product, 0);
        $alert = $this->waiting($product, 'task@example.com');
        $this->setStock($product, 5);

        $this->assertStringContainsString('Mug', $this->runTask([]));
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($alert)->Status);

        $this->assertStringContainsString('sent 1 back-in-stock', $this->runTask(['--run' => true]));
        $this->assertEmailSent('task@example.com');
    }

    public function testItSaysWhatCouldNotBeSent(): void
    {
        $product = $this->product('Mug');
        $this->setStock($product, 0);
        $this->waiting($product, 'task@example.com');
        $this->setStock($product, 5);
        $this->breakMail();

        $this->assertStringContainsString('1 email(s) could not be sent', $this->runTask(['--run' => true]));
    }

    public function testSchedule(): void
    {
        $this->runTask(['--schedule' => true]);
        $this->runTask(['--schedule' => true]);

        $this->assertCount(1, $this->jobs(ScanStockAlertsJob::class));
    }

    public function testLostEmailsCanBeSentAgain(): void
    {
        $product = $this->product('Mug');
        $this->setStock($product, 0);
        $before = $this->notified($this->waiting($product, 'before@example.com'), '2026-11-30 12:00:00');
        $lost = $this->notified($this->waiting($product, 'lost@example.com'), '2026-12-02 12:00:00');
        // The same customer lost two, and somebody else signed up again already.
        $this->notified($this->waiting($product, 'twice@example.com'), '2026-12-02 12:00:00');
        $this->notified($this->waiting($product, 'twice@example.com'), '2026-12-03 12:00:00');
        $this->notified($this->waiting($product, 'again@example.com'), '2026-12-02 12:00:00');
        $this->waiting($product, 'again@example.com');
        $failed = $this->waiting($product, 'failed@example.com');
        $failed->markFailed();
        $failed->write();

        $output = $this->runTask(['--resend-since' => '2026-12-01']);
        $this->assertStringContainsString('3 alert(s) to put back', $output);
        $this->assertStringContainsString('l•••@example.com', $output);
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($lost)->Status, 'Only a list without --run.');

        $output = $this->runTask(['--resend-since' => '2026-12-01', '--run' => true]);
        $this->assertStringContainsString('3 alert(s) back on the list', $output);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($lost)->Status, 'Sold out: they wait.');
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($failed)->Status);
        $this->assertSame(StockAlert::STATUS_NOTIFIED, $this->again($before)->Status);

        $this->setStock($product, 5);
        $this->assertSame(4, StockAlertService::create()->notifyBackInStock($product), 'Everybody gets one.');
    }

    public function testResendNeedsADate(): void
    {
        $this->runTask(['--resend-since' => 'last wednsday'], Command::INVALID);
    }

    private function notified(StockAlert $alert, string $time): StockAlert
    {
        $alert->markNotified();
        $alert->NotifiedAt = $time;
        $alert->write();

        return $alert;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runTask(array $options, int $expected = Command::SUCCESS): string
    {
        $task = SendStockAlertsTask::create();
        $buffer = new BufferedOutput();
        $output = new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer);
        $input = new ArrayInput($options, new InputDefinition($task->getOptions()));
        $this->assertSame($expected, $task->run($input, $output));

        return $buffer->fetch();
    }
}
