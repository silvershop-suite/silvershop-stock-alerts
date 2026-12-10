<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Control;

use SilverShop\Page\Product;
use SilverShop\StockAlerts\Control\StockAlertController;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverShop\StockAlerts\Tests\Support\ShopFixtures;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;

/**
 * The pages behind the links in the emails, and what somebody without JavaScript sees. They only say what is true.
 */
class StockAlertPagesTest extends FunctionalTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected static $use_draft_site = false;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        $this->logOut();
        Config::modify()->set(StockAlertController::class, 'max_subscribes_per_window', 0);
        $this->product = $this->product('T-shirt');
        $this->soldOut(true);
    }

    public function testConfirm(): void
    {
        $alert = StockAlertService::create()->subscribe($this->product, 'page@example.com');

        $this->assertPage('confirm/' . $alert->Token, "You're on the list", 'T-shirt');
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($alert)->Status);
        // Opened twice, as many people do.
        $this->assertPage('confirm/' . $alert->Token, "You're on the list");
    }

    public function testConfirmNamesTheProductOfAVariation(): void
    {
        $alert = $this->waiting($this->variation($this->product, ['Size' => 'M']), 'page@example.com');

        $this->assertPage('confirm/' . $alert->Token, "You're on the list", 'T-shirt (Size:M)');
    }

    public function testConfirmAfterUnsubscribing(): void
    {
        $alert = StockAlertService::create()->subscribe($this->product, 'page@example.com');
        $link = 'unsubscribe/' . basename($alert->UnsubscribeLink());
        $unsubscribed = $this->assertPage($link, "You've been unsubscribed");
        $this->assertStringNotContainsString('Sign up again', $unsubscribed);

        $page = $this->assertPage('confirm/' . $alert->Token);
        $this->assertStringNotContainsString("You're on the list", $page);
        $this->assertStringContainsString("You've been unsubscribed", $page);
        $this->assertStringContainsString('Sign up again', $page);
        $this->assertStringContainsString($this->product->Link(), $unsubscribed);
        $this->assertSame(StockAlert::STATUS_UNSUBSCRIBED, $this->again($alert)->Status);

        $this->assertSignsUpAgain($alert);
    }

    public function testConfirmAfterItExpired(): void
    {
        $alert = StockAlertService::create()->subscribe($this->product, 'page@example.com');
        $alert->markExpired();
        $alert->write();

        $page = $this->assertPage('confirm/' . $alert->Token, 'This sign-up has expired', 'T-shirt', 'Sign up again');
        $this->assertStringNotContainsString("You're on the list", $page);
        $this->assertSame(StockAlert::STATUS_EXPIRED, $this->again($alert)->Status);

        $this->assertSignsUpAgain($alert);
    }

    public function testConfirmAfterTheEmail(): void
    {
        $alert = $this->waiting($this->product, 'page@example.com');
        $alert->markNotified();
        $alert->write();

        $this->assertPage('confirm/' . $alert->Token, 'The email has been sent', 'Sign up again');
        $this->assertSignsUpAgain($alert);

        $alert->markFailed();
        $alert->write();
        StockAlert::get()->exclude('ID', $alert->ID)->removeAll();
        $this->assertPage('confirm/' . $alert->Token, "The email couldn't be sent", 'Sign up again');
    }

    public function testNothingToWaitForWhenItCanBeOrdered(): void
    {
        $alert = $this->waiting($this->product, 'page@example.com');
        $alert->markUnsubscribed();
        $alert->write();
        $this->soldOut(false);

        $page = $this->assertPage('confirm/' . $alert->Token, 'can be ordered now');
        $this->assertStringNotContainsString('Sign up again', $page);
    }

    public function testConfirmForAProductThatIsGone(): void
    {
        $waiting = $this->waiting($this->product, 'page@example.com');
        $expired = $this->waiting($this->product, 'other@example.com');
        $expired->markExpired();
        $expired->write();
        $this->onDraft(fn () => $this->product->doArchive());

        $this->assertPage('confirm/' . $waiting->Token, "This product isn't in the shop any more");
        $page = $this->assertPage('confirm/' . $expired->Token, 'This sign-up has expired', 'this product');
        $this->assertStringNotContainsString('Sign up again', $page);

        $this->post('stock-alert/resubscribe/' . $expired->Token, []);
        $this->assertSame(0, StockAlert::get()->filter('Email', 'other@example.com')->exclude('ID', $expired->ID)->count());
    }

    public function testALinkThatIsCheckedByAProgramSignsNobodyUp(): void
    {
        $alert = $this->waiting($this->product, 'page@example.com');
        $alert->markUnsubscribed();
        $alert->write();

        $this->assertPage('resubscribe/' . $alert->Token, "You've been unsubscribed");
        $this->assertSame(1, StockAlert::get()->count());
    }

    public function testAnUnknownLink(): void
    {
        $this->assertPage('confirm/nothing', 'This link is not valid');
        $this->assertPage('unsubscribe/nothing', 'This link is not valid');
        $this->assertPage('unsubscribe/999-' . str_repeat('a', 32), 'This link is not valid');
    }

    public function testAnErrorIsShownWithoutJavaScript(): void
    {
        $response = $this->signUp(['email' => 'no address', 'ProductID' => $this->product->ID]);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Please enter a valid email address.', $response->getBody());
        $this->assertStringContainsString('href="' . $this->product->Link() . '"', $response->getBody());

        $response = $this->signUp(['email' => 'page@example.com', 'ProductID' => 0]);
        $this->assertStringContainsString('we could not find that product', $response->getBody());

        Config::modify()->set(StockAlertController::class, 'max_subscribes_per_window', 1);
        $fields = ['email' => uniqid() . '@example.com', 'ProductID' => $this->product->ID];
        $this->assertSame(302, $this->signUp($fields)->getStatusCode());
        $this->assertSame(429, $this->signUp($fields)->getStatusCode());
    }

    public function testAnErrorIsStillJsonForTheScript(): void
    {
        $response = $this->signUp(['email' => 'x', 'ProductID' => $this->product->ID], 'application/json');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('invalid', json_decode($response->getBody(), true)['state']);
    }

    public function testNobodyWaitsForAConfirmationThatWasNotSent(): void
    {
        $this->breakMail();
        $fields = ['email' => 'page@example.com', 'ProductID' => $this->product->ID];

        $json = json_decode($this->signUp($fields, 'application/json')->getBody(), true);
        $this->assertFalse($json['ok']);
        $this->assertSame('error', $json['state']);
        $this->assertStringContainsString("couldn't send the confirmation email", $json['message']);

        $response = $this->signUp($fields);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('send the confirmation email', $response->getBody());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function signUp(array $fields, string $accept = 'text/html'): HTTPResponse
    {
        $this->autoFollowRedirection = false;

        return $this->post('stock-alert/subscribe', $fields, ['Accept' => $accept]);
    }

    /**
     * One click, without another email, and the old link knows about it.
     */
    private function assertSignsUpAgain(StockAlert $alert): void
    {
        $this->clearEmails();
        $response = $this->post('stock-alert/resubscribe/' . $alert->Token, []);
        $this->assertStringContainsString("You're on the list", html_entity_decode($response->getBody()));
        $this->assertNull($this->findEmail('page@example.com'));
        $active = StockAlert::get()->filter('Status', StockAlert::STATUS_VERIFIED);
        $this->assertSame(1, $active->count());
        $this->assertNotSame((int) $alert->ID, (int) $active->first()->ID);

        $this->assertPage('confirm/' . $alert->Token, "You're on the list");
        $this->post('stock-alert/resubscribe/' . $alert->Token, []);
        $this->assertSame(1, $active->count(), 'Twice is still one.');
    }

    private function assertPage(string $link, string ...$texts): string
    {
        $page = html_entity_decode($this->get('stock-alert/' . $link)->getBody(), ENT_QUOTES);
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $page);
        }

        return $page;
    }

    private function soldOut(bool $isSoldOut): void
    {
        $this->onDraft(function () use ($isSoldOut): void {
            $this->product->AllowPurchase = !$isSoldOut;
            $this->product->write();
            $this->product->publishSingle();
        });
    }
}
