<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Service;

use SilverShop\Page\Product;
use SilverShop\Page\ProductController;
use SilverShop\StockAlerts\Extension\StockAlertAccountExtension;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverShop\StockAlerts\Tests\Support\ShopFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Security\Member;

/**
 * Whose address is it? Anybody can make an account, and change the address in it to somebody else's.
 */
class MemberAddressTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logOut();
        $this->product = $this->product('Mug');
    }

    public function testAnotherAddressIsConfirmedFirst(): void
    {
        $member = $this->member('mallory@example.com');
        $alert = $this->signUp($member, 'victim@example.com');

        $this->assertSame(StockAlert::STATUS_PENDING, $alert->Status);
        $this->assertEmailSent('victim@example.com', null, 'Confirm your back-in-stock alert for Mug');
    }

    public function testTheAddressInTheAccountIsNoProof(): void
    {
        $member = $this->member('mallory@example.com');
        $member->Email = 'victim@example.com';
        $member->write();

        $this->assertSame(StockAlert::STATUS_PENDING, $this->signUp($member, 'victim@example.com')->Status);
        $this->assertEmailSent('victim@example.com');
    }

    public function testOnceConfirmedWhileLoggedInIsEnough(): void
    {
        $member = $this->member('anna@example.com');
        $alert = $this->signUp($member, 'anna@example.com');
        $this->assertSame(StockAlert::STATUS_PENDING, $alert->Status);

        $this->logInAs($member);
        $alert = StockAlertService::create()->confirmByToken($alert->Token);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $alert->Status);
        $this->assertSame((int) $member->ID, (int) $alert->MemberID);

        $this->clearEmails();
        $next = $this->signUp($member, 'Anna@Example.com', $this->product('Plate'));
        $this->assertSame(StockAlert::STATUS_VERIFIED, $next->Status);
        $this->assertNull($this->findEmail('anna@example.com'));

        // Not for another address, not for another member, and not when the shop always wants it.
        $this->assertSame(StockAlert::STATUS_PENDING, $this->signUp($member, 'other@example.com')->Status);
        $other = $this->member('mallory@example.com');
        $plate = $this->product('Other plate');
        $this->assertSame(StockAlert::STATUS_PENDING, $this->signUp($other, 'anna@example.com', $plate)->Status);
        Config::modify()->set(StockAlertService::class, 'member_auto_confirm', false);
        $bowl = $this->product('Bowl');
        $this->assertSame(StockAlert::STATUS_PENDING, $this->signUp($member, 'anna@example.com', $bowl)->Status);
    }

    public function testTheOwnerOfTheMailboxConfirmsForThemselves(): void
    {
        $mallory = $this->member('mallory@example.com');
        $alert = $this->signUp($mallory, 'victim@example.com');

        // Logged out: the alert is on, but it says nothing about Mallory.
        StockAlertService::create()->confirmByToken($alert->Token);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $this->again($alert)->Status);
        $plate = $this->product('Plate');
        $this->assertSame(StockAlert::STATUS_PENDING, $this->signUp($mallory, 'victim@example.com', $plate)->Status);

        // Logged in: it is theirs.
        $victim = $this->member('victim@example.com');
        $this->logInAs($victim);
        StockAlertService::create()->confirmByToken($alert->Token);
        $this->assertSame((int) $victim->ID, (int) $this->again($alert)->MemberID);
        $this->assertNotContains((int) $alert->ID, $this->alertsOf($mallory));
    }

    public function testASiteThatChecksAddressesCanSaySo(): void
    {
        StockAlertService::add_extension(CheckedAddressExtension::class);
        try {
            $alert = $this->signUp($this->member('checked@example.com'), 'checked@example.com');
        } finally {
            StockAlertService::remove_extension(CheckedAddressExtension::class);
        }

        $this->assertSame(StockAlert::STATUS_VERIFIED, $alert->Status);
    }

    public function testAnAlertOfSomebodyElseIsNotTakenOver(): void
    {
        $theirs = $this->waiting($this->product, 'victim@example.com');
        $mallory = $this->member('mallory@example.com');

        $this->signUp($mallory, 'victim@example.com');
        $this->assertSame(0, (int) $this->again($theirs)->MemberID);
        $this->assertSame([], $this->alertsOf($mallory));
    }

    public function testAnAlertIsNotCaughtInAdvance(): void
    {
        // Mallory asks first, then the owner of the address does, without an account.
        $mallory = $this->member('mallory@example.com');
        $first = $this->signUp($mallory, 'victim@example.com');
        $alert = StockAlertService::create()->subscribe($this->product, 'victim@example.com');
        $this->assertSame((int) $first->ID, (int) $alert->ID);
        StockAlertService::create()->confirmByToken($alert->Token);
        $this->assertSame([], $this->alertsOf($mallory));

        // Nor with "sign up again" under the email that Mallory had sent.
        $plate = $this->product('Plate');
        $alert = $this->signUp($mallory, 'victim@example.com', $plate);
        $alert->markExpired();
        $alert->write();
        $again = StockAlertService::create()->resubscribeByToken($alert->Token);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $again->Status);
        $this->assertSame([], $this->alertsOf($mallory));
    }

    public function testAMemberKeepsWhatTheyConfirmed(): void
    {
        $member = $this->member('anna@example.com');
        $alert = $this->signUp($member, 'anna@example.com');
        $this->assertSame([(int) $alert->ID], $this->alertsOf($member), 'Also before it is confirmed.');
        $this->logInAs($member);
        StockAlertService::create()->confirmByToken($alert->Token);
        $this->logOut();

        // Somebody else types the same address.
        StockAlertService::create()->subscribe($this->product, 'anna@example.com');
        $this->signUp($this->member('mallory@example.com'), 'anna@example.com');
        $this->assertSame([(int) $alert->ID], $this->alertsOf($member));
    }

    public function testAChangedAddressShowsNothingOfSomebodyElse(): void
    {
        $this->waiting($this->product, 'victim@example.com');
        $watch = $this->waiting($this->product, 'victim@example.com', StockAlert::TYPE_PRICE_DROP);
        $mallory = $this->member('mallory@example.com');
        $own = $this->signUp($mallory, 'mallory@example.com');
        $mallory->Email = 'victim@example.com';
        $mallory->write();

        $this->assertSame([(int) $own->ID], $this->alertsOf($mallory), 'Only what Mallory asked for.');

        $this->logInAs($mallory);
        $page = ProductController::create($this->product);
        $this->assertNull($page->CurrentPriceWatch());
        $this->assertSame('', $page->ActivePriceWatches());

        // The one whose alert it is does see it.
        $watch->MemberID = $mallory->ID;
        $watch->write();
        $this->assertSame((int) $watch->ID, (int) $page->CurrentPriceWatch()?->ID);
        $this->assertSame('0', $page->ActivePriceWatches());
    }

    public function testTheLinkOnTheAccountPageCannotConfirm(): void
    {
        $mallory = $this->member('mallory@example.com');
        $alert = $this->signUp($mallory, 'victim@example.com');
        $this->assertSame([(int) $alert->ID], $this->alertsOf($mallory));

        // What Mallory can see of it.
        $link = $alert->UnsubscribeLink();
        $this->assertStringNotContainsString($alert->Token, $link);
        $key = basename($link);
        $service = StockAlertService::create();
        $this->assertNull($service->confirmByToken($key));
        $this->assertNull($service->resubscribeByToken($key));
        $this->assertSame(StockAlert::STATUS_PENDING, $this->again($alert)->Status);

        $this->assertNull($service->unsubscribeByToken($alert->ID . '-' . str_repeat('0', 32)));
        $this->assertSame(StockAlert::STATUS_UNSUBSCRIBED, $service->unsubscribeByToken($key)->Status);
    }

    public function testUnsubscribeLinksInOlderEmailsStillWork(): void
    {
        $alert = $this->waiting($this->product, 'older@example.com');

        StockAlertService::create()->unsubscribeByToken($alert->Token);
        $this->assertSame(StockAlert::STATUS_UNSUBSCRIBED, $this->again($alert)->Status);
    }

    private function member(string $email): Member
    {
        $member = Member::create();
        $member->Email = $email;
        $member->write();

        return $member;
    }

    private function signUp(Member $member, string $email, ?Product $product = null): StockAlert
    {
        return StockAlertService::create()->subscribe($product ?? $this->product, $email, ['Member' => $member]);
    }

    /**
     * @return list<int>
     */
    private function alertsOf(Member $member): array
    {
        $this->logInAs($member);
        $ids = array_map('intval', (new StockAlertAccountExtension())->MemberStockAlerts()->column('ID'));
        $this->logOut();

        return $ids;
    }
}

class CheckedAddressExtension extends Extension implements TestOnly
{
    public function updateIsConfirmedAddress(bool &$isConfirmed, Member $member, string $email): void
    {
        $isConfirmed = $isConfirmed || $member->Email === $email;
    }
}
