<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Extension;

use SilverShop\Page\Product;
use SilverShop\StockAlerts\Job\NotifyBackInStockJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;

/**
 * The restock trigger needs silvershop/stock (only a `suggest`), so this is skipped without it. From the restock to the
 * email: {@see \SilverShop\StockAlerts\Tests\Service\SendingTest}.
 */
class RestockDetectionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('SilverShop\\Stock\\Model\\ProductWarehouseStock')) {
            $this->markTestSkipped('silvershop/stock is not installed.');
        }
    }

    public function testRestockEnqueuesDispatchForVerifiedWaiter(): void
    {
        $warehouseClass = 'SilverShop\\Stock\\Model\\ProductWarehouse';
        $stockClass = 'SilverShop\\Stock\\Model\\ProductWarehouseStock';

        $product = Product::create();
        $product->Title = 'Restock me';
        $product->BasePrice = 10;
        $product->write();

        $warehouse = $warehouseClass::create();
        $warehouse->Title = 'Test warehouse';
        $warehouse->write();

        // Out of stock to begin with.
        $stock = $stockClass::create();
        $stock->ProductID = $product->ID;
        $stock->ProductClass = Product::class;
        $stock->WarehouseID = $warehouse->ID;
        $stock->Quantity = '0';
        $stock->write();

        // An armed waiter.
        $alert = StockAlertService::create()->subscribe($product, 'waiter@example.com');
        $alert->confirm();
        $alert->write();

        $before = QueuedJobDescriptor::get()->filter('Implementation', NotifyBackInStockJob::class)->count();

        // Restock: 0 -> 5 should flip availability and enqueue a dispatch job.
        $stock->Quantity = '5';
        $stock->write();

        $after = QueuedJobDescriptor::get()->filter('Implementation', NotifyBackInStockJob::class)->count();
        $this->assertSame($before + 1, $after, 'A restock enqueues a NotifyBackInStockJob.');
    }

    public function testOutOfStockAgainOnlyRearmsWhenTheShopWantsThat(): void
    {
        $warehouseClass = 'SilverShop\\Stock\\Model\\ProductWarehouse';
        $stockClass = 'SilverShop\\Stock\\Model\\ProductWarehouseStock';

        $product = Product::create();
        $product->Title = 'Cycle me';
        $product->BasePrice = 10;
        $product->write();

        $warehouse = $warehouseClass::create();
        $warehouse->Title = 'Test warehouse';
        $warehouse->write();

        // In stock to begin with.
        $stock = $stockClass::create();
        $stock->ProductID = $product->ID;
        $stock->ProductClass = Product::class;
        $stock->WarehouseID = $warehouse->ID;
        $stock->Quantity = '5';
        $stock->write();

        // A subscriber who was already notified on the previous restock.
        $alert = StockAlertService::create()->subscribe($product, 'cycle@example.com');
        $alert->confirm();
        $alert->markNotified();
        $alert->write();

        // Goes out of stock again (5 → 0): one sign-up is one email.
        $stock->Quantity = '0';
        $stock->write();
        $this->assertSame(StockAlert::STATUS_NOTIFIED, StockAlert::get()->byID($alert->ID)->Status);

        // With auto_rearm the fired alert is re-armed for the next restock.
        Config::modify()->set(StockAlertService::class, 'auto_rearm', true);
        $stock->Quantity = '5';
        $stock->write();
        $stock->Quantity = '0';
        $stock->write();

        $this->assertSame(
            StockAlert::STATUS_VERIFIED,
            StockAlert::get()->byID($alert->ID)->Status,
            'Going out of stock again re-arms the notified alert.'
        );
    }
}
