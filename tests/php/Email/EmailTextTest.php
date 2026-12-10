<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Email;

use SilverShop\Model\Variation\Variation;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverShop\StockAlerts\Tests\Support\ShopFixtures;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;

/**
 * What the emails say: which product, and how to stop.
 */
class EmailTextTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        DateVariation::class,
    ];

    public function testAVariationIsNamedWithItsProduct(): void
    {
        $variation = $this->variation($this->product('T-shirt'), ['Size' => 'M', 'Colour' => 'Red']);
        $name = 'T-shirt (Size:M, Colour:Red)';
        $service = StockAlertService::create();

        $alert = $service->subscribe($variation, 'name@example.com');
        $this->assertSame($name, $alert->getBuyableTitle());
        $this->assertNames('Confirm your back-in-stock alert for ' . $name, $name);

        $this->clearEmails();
        $service->sendBackInStock($alert);
        $this->assertNames($name . ' is back in stock', $name);

        $this->clearEmails();
        $service->sendPriceDrop($alert);
        $this->assertNames('The price dropped on ' . $name, $name);
    }

    public function testADateIsNamedWithItsCourse(): void
    {
        $date = $this->onDraft(function (): DateVariation {
            $date = DateVariation::create();
            $date->ProductID = $this->product('Pottery class')->ID;
            $date->write();
            $date->publishSingle();

            return $date;
        });

        $alert = $this->waiting($date, 'name@example.com');
        $this->assertSame('Pottery class (Tue 12 Jan 2027, 19:00)', $alert->getBuyableTitle());
    }

    public function testOtherNames(): void
    {
        $product = $this->product('Mug');
        $this->assertSame('Mug', $this->waiting($product, 'a@example.com')->getBuyableTitle());
        // Without options there is nothing to add.
        $this->assertSame('Mug', $this->waiting($this->variation($product, []), 'b@example.com')->getBuyableTitle());
        // Already in there.
        $full = $this->variation($product, ['Model' => 'Mug with ear']);
        $this->assertSame('Model:Mug with ear', $this->waiting($full, 'c@example.com')->getBuyableTitle());
        // Gone.
        $alert = $this->waiting($full, 'd@example.com');
        $this->onDraft(static fn () => $full->doArchive());
        $this->assertSame('', $this->again($alert)->getBuyableTitle());
        $this->assertSame('(removed product)', $this->again($alert)->getBuyableSummary());
    }

    public function testANameWithSpecialCharacters(): void
    {
        $alert = $this->waiting($this->product('Socks <3 & "more"'), 'name@example.com');
        StockAlertService::create()->sendBackInStock($alert);

        $email = $this->findEmail('name@example.com');
        $this->assertSame('Socks <3 & "more" is back in stock', $email['Subject']);
        $this->assertStringContainsString('<strong>Socks &lt;3 &amp; &quot;more&quot;</strong>', $email['Content']);
        $this->assertStringContainsString('Socks <3 & "more" is back in stock.', $email['PlainContent']);
    }

    public function testThePlainTextSaysWhatTheUnsubscribeAddressIs(): void
    {
        $service = StockAlertService::create();
        $product = $this->product('Mug');
        foreach ([StockAlert::TYPE_BACK_IN_STOCK, StockAlert::TYPE_PRICE_DROP] as $type) {
            $alert = $service->subscribe($product, 'plain@example.com', ['Type' => $type]);
            $this->assertStringContainsString('unsubscribe: ' . $alert->UnsubscribeLink(), $this->plain());
            $type === StockAlert::TYPE_PRICE_DROP ? $service->sendPriceDrop($alert) : $service->sendBackInStock($alert);
            $this->assertStringContainsString("\nUnsubscribe: " . $alert->UnsubscribeLink(), $this->plain());
        }
    }

    private function plain(): string
    {
        $text = (string) $this->findEmail('plain@example.com')['PlainContent'];
        $this->clearEmails();

        return $text;
    }

    private function assertNames(string $subject, string $name): void
    {
        $email = $this->findEmail('name@example.com');
        $this->assertSame($subject, $email['Subject']);
        $this->assertStringContainsString("<strong>$name</strong>", $email['Content']);
        $this->assertStringContainsString($name, $email['PlainContent']);
    }
}

/**
 * Like a session of silvershop-suite/courses: what can be chosen is a date.
 */
class DateVariation extends Variation implements TestOnly
{
    private static string $table_name = 'StockAlerts_DateVariation';

    public function getTitle(): string
    {
        return 'Tue 12 Jan 2027, 19:00';
    }
}
