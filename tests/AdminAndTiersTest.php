<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Auth;
use Signera\Controllers\AdminPaymentController;
use Signera\Controllers\UserController;
use Signera\Db;
use Signera\HttpError;
use Signera\Payments\Money;
use Signera\Tiers;

/** Scenario 12 och 13 samt hjälpklasser. */
final class AdminAndTiersTest extends TestCase
{
    public function testRegularUserCannotChangeTierThroughTheService(): void
    {
        $user = $this->makeUser('free', 'uploader');
        try {
            Tiers::change($user, (int) $user['id'], 'paid');
            $this->fail('Förväntade 403');
        } catch (HttpError $e) {
            $this->assertSame(403, $e->getCode());
        }
        $this->assertSame('free', $this->reload($user, 'users')['tier']);
    }

    public function testRegularUserCannotChangeTierThroughTheEndpoint(): void
    {
        $user = $this->makeUser('paid', 'uploader');
        $_SESSION['user_id'] = (int) $user['id'];
        Auth::forget();
        $_POST = ['tier' => 'free'];

        try {
            UserController::setTier(['id' => (string) $user['id']]);
            $this->fail('Förväntade 403');
        } catch (HttpError $e) {
            $this->assertSame(403, $e->getCode());
        } finally {
            $_POST = [];
        }
        $this->assertSame('paid', $this->reload($user, 'users')['tier'], 'Användaren kan inte göra sig själv gratis');
    }

    public function testNonAdminCannotListUsersOrPaymentsEither(): void
    {
        $user = $this->makeUser('paid', 'uploader');
        $_SESSION['user_id'] = (int) $user['id'];
        Auth::forget();
        foreach ([fn () => UserController::index(), fn () => AdminPaymentController::index(), fn () => UserController::payments(['id' => '1'])] as $call) {
            try {
                $call();
                $this->fail('Förväntade 403');
            } catch (HttpError $e) {
                $this->assertSame(403, $e->getCode());
            }
        }
    }

    public function testAdminCanChangeTierAndItIsLogged(): void
    {
        $admin = $this->makeUser('free', 'admin');
        $user = $this->makeUser('free', 'uploader');

        $this->assertTrue(Tiers::change($admin, (int) $user['id'], 'paid'));

        $row = $this->reload($user, 'users');
        $this->assertSame('paid', $row['tier']);
        $this->assertNotNull($row['tier_changed_at']);
        $this->assertSame((int) $admin['id'], (int) $row['tier_changed_by']);
        $log = Db::one('SELECT * FROM tier_changes WHERE user_id = ?', [$user['id']]);
        $this->assertSame(['free', 'paid', (int) $admin['id']], [$log['old_tier'], $log['new_tier'], (int) $log['changed_by']]);
        $this->assertSame('uploader', $row['role'], 'Kategoriändring rör inte rollen');
    }

    public function testNoOpChangeIsNotLoggedAndInvalidTierIsRefused(): void
    {
        $admin = $this->makeUser('free', 'admin');
        $user = $this->makeUser('paid', 'uploader');

        $this->assertFalse(Tiers::change($admin, (int) $user['id'], 'paid'));
        $this->assertSame(0, (int) Db::one('SELECT COUNT(*) AS n FROM tier_changes')['n']);
        $this->expectException(HttpError::class);
        Tiers::change($admin, (int) $user['id'], 'vip');
    }

    public function testAdminRoleIsIndependentOfTier(): void
    {
        $admin = $this->makeUser('paid', 'admin');
        $other = $this->makeUser('free', 'admin');
        Tiers::change($other, (int) $admin['id'], 'free');
        Tiers::change($other, (int) $admin['id'], 'paid');
        $this->assertSame('admin', $this->reload($admin, 'users')['role']);
    }

    public function testChangingTierNeverAffectsExistingOrStartedDocuments(): void
    {
        $admin = $this->makeUser('free', 'admin');
        $user = $this->makeUser('free', 'uploader');
        $freeDoc = $this->makeDocument($user);                       // skickat gratis
        Tiers::change($admin, (int) $user['id'], 'paid');
        $paidDraft = $this->makeDocument($this->reload($user, 'users')); // påbörjat som betalande
        Tiers::change($admin, (int) $user['id'], 'free');

        $this->assertSame('pending', $this->reload($freeDoc, 'documents')['status']);
        $this->assertSame(0, (int) $this->reload($freeDoc, 'documents')['payment_required']);
        $this->assertSame('draft', $this->reload($paidDraft, 'documents')['status'], 'Ett påbörjat betalningspliktigt ärende förblir det');
        $this->assertSame(1, (int) $this->reload($paidDraft, 'documents')['payment_required']);
    }

    public function testCsvCellsCannotInjectSpreadsheetFormulas(): void
    {
        foreach (['=HYPERLINK("x")', '+1', '-1', '@SUM(A1)'] as $bad) {
            $this->assertSame("'" . $bad, AdminPaymentController::safeCell($bad));
        }
        $this->assertSame('Anna Svensson', AdminPaymentController::safeCell('Anna Svensson'));
        $this->assertSame('10,00', AdminPaymentController::safeCell('10,00'));
    }

    public function testMoneyIsExactIntegerArithmetic(): void
    {
        $this->assertSame('10.00', Money::toDecimalString(1000));
        $this->assertSame('0.05', Money::toDecimalString(5));
        $this->assertSame('1234.56', Money::toDecimalString(123456));
        $this->assertSame(1000, Money::parseToOre('10.00'));
        $this->assertSame(1000, Money::parseToOre('10'));
        $this->assertSame(1050, Money::parseToOre('10.5'));
        $this->assertSame(58, Money::parseToOre('0.58'));
        $this->assertNull(Money::parseToOre('10.001'));
        $this->assertNull(Money::parseToOre('-1.00'));
        $this->assertNull(Money::parseToOre(10.0));
        $this->assertNull(Money::parseToOre(null));
        $this->assertSame("10,00\u{00A0}kr", Money::format(1000, 'SEK'));
    }
}
