<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Support;

use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Real products on the live site, the queue as a cron job runs it, and mail that can go wrong.
 */
trait ShopFixtures
{
    protected TestLogger $log;

    protected function listenToLog(): TestLogger
    {
        $this->log = new TestLogger();
        Injector::inst()->registerService($this->log, LoggerInterface::class);

        return $this->log;
    }

    protected function product(string $title = 'Mug', float $price = 10.0): Product
    {
        return $this->onDraft(static function () use ($title, $price): Product {
            $product = Product::create();
            $product->Title = $title;
            $product->BasePrice = $price;
            $product->AllowPurchase = true;
            $product->write();
            $product->publishSingle();

            return $product;
        });
    }

    /**
     * @param array<string, string> $options
     */
    protected function variation(Product $product, array $options, float $price = 20.0): Variation
    {
        return $this->onDraft(static function () use ($product, $options, $price): Variation {
            $variation = Variation::create();
            $variation->ProductID = $product->ID;
            $variation->Price = $price;
            $variation->write();
            foreach ($options as $name => $value) {
                $type = AttributeType::create();
                $type->Name = $type->Label = $name;
                $type->write();
                $option = AttributeValue::create();
                $option->TypeID = $type->ID;
                $option->Value = $value;
                $option->write();
                $variation->AttributeValues()->add($option);
            }
            $variation->publishSingle();

            return $variation;
        });
    }

    protected function waiting(
        Product|Variation $buyable,
        string $email,
        string $type = StockAlert::TYPE_BACK_IN_STOCK
    ): StockAlert {
        $alert = StockAlertService::create()->subscribe($buyable, $email, ['Consent' => true, 'Type' => $type]);
        Assert::assertSame(StockAlert::STATUS_VERIFIED, $alert->Status);

        return $alert;
    }

    protected function again(StockAlert $alert): StockAlert
    {
        return StockAlert::get()->byID($alert->ID);
    }

    /**
     * Sets the stock of a product or variation, the way the CMS does. Needs silvershop/stock.
     */
    protected function setStock(Product|Variation $buyable, int $quantity): void
    {
        $class = 'SilverShop\Stock\Model\ProductWarehouse';
        if (!class_exists($class)) {
            Assert::markTestSkipped('silvershop/stock is not installed.');
        }
        $warehouse = $class::get()->first();
        if (!$warehouse) {
            $warehouse = $class::create();
            $warehouse->Title = 'Warehouse';
            $warehouse->write();
        }
        $stock = $buyable->getStockForWarehouse($warehouse);
        $stock->Quantity = (string) $quantity;
        $stock->write();
    }

    /**
     * Every job that is due, from the command line.
     */
    protected function runQueue(): void
    {
        $this->onCommandLine(static function (): void {
            $service = QueuedJobService::singleton();
            while ($job = $service->getNextPendingJob(QueuedJob::QUEUED)) {
                ob_start();
                $service->runJob($job->ID);
                ob_end_clean();
            }
        });
    }

    /**
     * Without the controller and the request that a test always has, and a cron job never.
     */
    protected function onCommandLine(callable $callback): mixed
    {
        $injector = Injector::inst();
        $controllers = [];
        while ($controller = Controller::curr()) {
            $controllers[] = $controller;
            $controller->popCurrent();
        }
        $request = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        $injector->unregisterNamedObject(HTTPRequest::class);

        try {
            $result = Versioned::withVersionedMode(static function () use ($callback): mixed {
                Versioned::set_stage(Versioned::LIVE);

                return $callback();
            });
        } finally {
            $isLeftBehind = $injector->has(HTTPRequest::class);
            if ($request) {
                $injector->registerService($request, HTTPRequest::class);
            }
            foreach (array_reverse($controllers) as $controller) {
                $controller->pushCurrent();
            }
        }
        Assert::assertFalse($isLeftBehind, 'No request is left behind for other jobs.');

        return $result;
    }

    protected function onDraft(callable $callback): mixed
    {
        return Versioned::withVersionedMode(static function () use ($callback): mixed {
            Versioned::set_stage(Versioned::DRAFT);

            return $callback();
        });
    }

    /**
     * From now on the mail server refuses this address, or everything.
     */
    protected function breakMail(string $onlyFor = ''): BrokenMailer
    {
        $current = Injector::inst()->get(MailerInterface::class);
        $mailer = new BrokenMailer($current instanceof BrokenMailer ? $current->mailer : $current, $onlyFor);
        Injector::inst()->registerService($mailer, MailerInterface::class);

        return $mailer;
    }

    protected function repairMail(): void
    {
        $current = Injector::inst()->get(MailerInterface::class);
        if ($current instanceof BrokenMailer) {
            Injector::inst()->registerService($current->mailer, MailerInterface::class);
        }
    }

    /**
     * @return list<QueuedJobDescriptor>
     */
    protected function jobs(string $class, string $status = QueuedJob::STATUS_NEW): array
    {
        return QueuedJobDescriptor::get()
            ->filter(['Implementation' => $class, 'JobStatus' => $status])
            ->sort('ID')
            ->toArray();
    }
}
