<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Auth;
use Signera\Controllers\AccountController;
use Signera\Controllers\AdminPaymentController;
use Signera\Controllers\DocumentController;
use Signera\Controllers\PaymentController;
use Signera\Controllers\UserController;
use Signera\HttpError;
use Signera\Payments\PaymentService;

/** Rendering av de nya och ändrade sidorna. Fångar fel i mallar och behörighetskontroller. */
final class PagesTest extends TestCase
{
    private function login(array $user): void
    {
        $_SESSION['user_id'] = (int) $user['id'];
        Auth::forget();
        $_GET = [];
    }

    private function html(callable $page): string
    {
        ob_start();
        try {
            $page();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = [];
        }
    }

    public function testNewDocumentPageShowsPriceOnlyForPayingUsers(): void
    {
        $paid = $this->makeUser('paid');
        $this->login($paid);
        $html = $this->html(fn () => DocumentController::create());
        $this->assertStringContainsString('10,00', $html);
        $this->assertStringContainsString('Spara och granska', $html);

        $free = $this->makeUser('free');
        $this->login($free);
        $html = $this->html(fn () => DocumentController::create());
        $this->assertStringNotContainsString('Kostnad', $html);
        $this->assertStringContainsString('Skicka för signering', $html, 'Gratisanvändare ser samma formulär som förut');
    }

    public function testDraftPageShowsTotalPriceAndPayButtonToOwnerOnly(): void
    {
        $owner = $this->makeUser('paid');
        $doc = $this->makeDocument($owner);
        $this->login($owner);

        $html = $this->html(fn () => DocumentController::show(['id' => (string) $doc['id']]));

        $this->assertStringContainsString('Godkänn och betala', $html);
        $this->assertStringContainsString('10,00', $html);
        $this->assertStringContainsString('/documents/' . $doc['id'] . '/pay', $html);
        $this->assertStringContainsString('Kasta utkast', $html);

        $admin = $this->makeUser('free', 'admin');
        $this->login($admin);
        $adminHtml = $this->html(fn () => DocumentController::show(['id' => (string) $doc['id']]));
        $this->assertStringNotContainsString('/pay"', $adminHtml, 'Bara ägaren kan betala');
    }

    public function testDraftPageShowsStoredPriceOfExistingOrder(): void
    {
        $owner = $this->makeUser('paid');
        $doc = $this->makeDocument($owner);
        PaymentService::startCheckout($owner, $doc);
        $this->configure('payments.price_ore', 9900);
        $this->login($owner);

        $html = $this->html(fn () => DocumentController::show(['id' => (string) $doc['id']]));

        $this->assertStringContainsString('10,00', $html);
        $this->assertStringNotContainsString('99,00', $html);
    }

    public function testFreeUserDocumentPageIsUnchanged(): void
    {
        $free = $this->makeUser('free');
        $doc = $this->makeDocument($free);
        $this->login($free);

        $html = $this->html(fn () => DocumentController::show(['id' => (string) $doc['id']]));

        $this->assertStringNotContainsString('Betala', $html);
        $this->assertStringContainsString('Avbryt signeringen', $html);
    }

    public function testStrangerCannotOpenAnotherUsersDraftOrPayments(): void
    {
        $owner = $this->makeUser('paid');
        $doc = $this->makeDocument($owner);
        $stranger = $this->makeUser('paid');
        $this->login($stranger);

        $this->expectException(HttpError::class);
        $this->html(fn () => DocumentController::show(['id' => (string) $doc['id']]));
    }

    public function testPaymentHistoryListsOnlyOwnPayments(): void
    {
        $a = $this->makeUser('paid');
        $b = $this->makeUser('paid');
        $docA = $this->makeDocument($a);
        $docB = $this->makeDocument($b);
        $this->payFully($a, $docA);
        PaymentService::startCheckout($b, $docB);
        $refA = PaymentService::activeForDocument((int) $docA['id'])['reference'];
        $refB = PaymentService::activeForDocument((int) $docB['id'])['reference'];

        $this->login($a);
        $html = $this->html(fn () => PaymentController::history());

        $this->assertStringContainsString($refA, $html);
        $this->assertStringNotContainsString($refB, $html);
        $this->assertStringContainsString('Genomförd', $html);
    }

    public function testAdminOverviewShowsFiguresAndFiltersAndRefusesOthers(): void
    {
        $admin = $this->makeUser('free', 'admin');
        $paid = $this->makeUser('paid');
        $this->makeUser('free');
        $this->payFully($paid, $this->makeDocument($paid));
        $failed = $this->makeDocument($paid);
        PaymentService::startCheckout($paid, $failed);
        \Signera\Payments\PaymentService::setStatus((int) PaymentService::activeForDocument((int) $failed['id'])['id'], 'failed');

        $this->login($admin);
        $html = $this->html(fn () => AdminPaymentController::index());
        $this->assertStringContainsString('Bruttoförsäljning', $html);
        $this->assertStringContainsString('10,00', $html);
        $this->assertStringContainsString('Gratisanvändare', $html);
        $this->assertStringContainsString('inte vinst', $html, 'Brutto beskrivs aldrig som vinst');

        $_GET = ['status' => 'failed'];
        $filtered = $this->html(fn () => AdminPaymentController::index());
        $this->assertStringContainsString('Misslyckad', $filtered);
        $this->assertStringNotContainsString('Genomförd</span>', $filtered, 'Filtret döljer genomförda betalningar');

        $this->login($paid);
        $this->expectException(HttpError::class);
        $this->html(fn () => AdminPaymentController::index());
    }

    public function testUsersPageShowsTierFilterAndHistoryOfChange(): void
    {
        $admin = $this->makeUser('free', 'admin');
        $paid = $this->makeUser('paid');
        $free = $this->makeUser('free', 'uploader');
        \Signera\Tiers::change($admin, (int) $free['id'], 'free');
        \Signera\Tiers::change($admin, (int) $paid['id'], 'free');
        $this->login($admin);

        $all = $this->html(fn () => UserController::index());
        $this->assertStringContainsString('Kategori', $all);
        $this->assertStringContainsString('av ' . $admin['name'], $all, 'Visar vem som ändrade kategorin');

        $_GET = ['tier' => 'paid'];
        $filtered = $this->html(fn () => UserController::index());
        $this->assertStringNotContainsString($paid['email'], $filtered);
    }

    public function testRegisterAndLegalPagesRenderWithPlaceholderWarning(): void
    {
        $html = $this->html(fn () => AccountController::registerForm());
        $this->assertStringContainsString('Skapa konto', $html);
        $this->assertStringContainsString('name="website"', $html, 'Honeypot finns');
        $this->assertArrayHasKey('register_shown_at', $_SESSION);

        $terms = $this->html(fn () => AccountController::terms());
        $this->assertStringContainsString('PLATSHÅLLARE', $terms);
        $privacy = $this->html(fn () => AccountController::privacy());
        $this->assertStringContainsString('PLATSHÅLLARE', $privacy);
    }

    public function testRegisterPageIsNotFoundWhenRegistrationIsOff(): void
    {
        $this->configure('registration_enabled', false);
        $this->expectException(HttpError::class);
        $this->html(fn () => AccountController::registerForm());
    }
}
