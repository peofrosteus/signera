<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Db;
use Signera\Payments\PayPalException;
use Signera\Payments\PaymentService;

/** Scenario 3, 16 och 17: gratisflödet är oförändrat och oberoende av betalningsfunktionen. */
final class FreeFlowTest extends TestCase
{
    public function testFreeUserSendsWithoutPayment(): void
    {
        $user = $this->makeUser('free');
        $this->assertFalse(PaymentService::requiredFor($user));

        $doc = $this->makeDocument($user);

        $this->assertSame('pending', $doc['status']);
        $this->assertSame(0, (int) $doc['payment_required']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']), 'Båda undertecknarna får sin inbjudan direkt');
        $this->assertSame(0, $this->paymentCount());
        $this->assertSame(0, $this->paypal->createCalls);
    }

    public function testFreeAdminIsStillAdmin(): void
    {
        $admin = $this->makeUser('free', 'admin');
        $this->assertSame('admin', $admin['role']);
        $this->assertFalse(PaymentService::requiredFor($admin));
        $paidAdmin = $this->makeUser('paid', 'admin');
        $this->assertTrue(PaymentService::requiredFor($paidAdmin), 'Roll och kategori är oberoende av varandra');
        $this->assertSame('admin', $paidAdmin['role']);
    }

    public function testPaymentsCanBeSwitchedOffGlobally(): void
    {
        $this->configure('payments.enabled', false);
        $paid = $this->makeUser('paid');

        $this->assertFalse(PaymentService::requiredFor($paid));
        $doc = $this->makeDocument($paid);
        $this->assertSame('pending', $doc['status'], 'Med funktionen avstängd gäller det tidigare kostnadsfria flödet');
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
        $this->assertSame(0, $this->paypal->createCalls);
    }

    public function testPayPalOutageDoesNotAffectFreeUsers(): void
    {
        $this->paypal->failAll = new PayPalException('PayPal är nere', 503, 'SERVICE_UNAVAILABLE', '', true);
        $free = $this->makeUser('free');

        $doc = $this->makeDocument($free);

        $this->assertSame('pending', $doc['status']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
        $this->assertSame(0, $this->paypal->getCalls + $this->paypal->createCalls, 'Gratisflödet rör aldrig PayPal');
    }

    public function testPayPalOutageNeverLetsPaidUsersSendForFree(): void
    {
        $this->paypal->failAll = new PayPalException('PayPal är nere', 503, 'SERVICE_UNAVAILABLE', '', true);
        $paid = $this->makeUser('paid');
        $doc = $this->makeDocument($paid);

        $result = PaymentService::startCheckout($paid, $doc);

        $this->assertSame('processing', $result['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
        $this->assertSame(0, $this->invitesSent((int) $doc['id']));
    }

    public function testMisconfiguredPayPalNeverLetsPaidUsersSendForFree(): void
    {
        $this->configure('payments.paypal.client_secret', '');
        $paid = $this->makeUser('paid');
        $doc = $this->makeDocument($paid);
        $this->assertTrue(PaymentService::requiredFor($paid), 'Felkonfigurerad betalning får inte göra tjänsten gratis');

        $this->expectException(\Signera\Payments\PaymentException::class);
        try {
            PaymentService::startCheckout($paid, $doc);
        } finally {
            $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
            $this->assertSame(0, $this->invitesSent((int) $doc['id']));
        }
    }
}
