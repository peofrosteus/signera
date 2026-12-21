<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Db;
use Signera\HttpError;
use Signera\Payments\PayPalException;
use Signera\Payments\PaymentException;
use Signera\Payments\PaymentService;

/** Scenario 4–8, 11, 18 och 19 samt betalningsflödets felfall. */
final class PaymentFlowTest extends TestCase
{
    public function testPaidUserDocumentIsDraftAndNothingIsSent(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);

        $this->assertSame('draft', $doc['status']);
        $this->assertSame(1, (int) $doc['payment_required']);
        $this->assertSame(0, $this->invitesSent((int) $doc['id']), 'Obetalda ärenden får inte skickas');
        $this->assertSame(0, $this->signRequestMails());
        $this->assertNull(Db::one('SELECT id FROM signers WHERE document_id = ? AND last_sent_at IS NOT NULL', [$doc['id']]));

        \Signera\Documents::dispatchInvites((int) $doc['id']);
        $this->assertSame(0, $this->invitesSent((int) $doc['id']), 'Inte ens ett direktanrop skickar ett utkast');
    }

    public function testCompletedPaymentActivatesTheRightDocumentAndSendsOnce(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $other = $this->makeDocument($user);

        $result = $this->payFully($user, $doc);

        $this->assertSame('paid', $result['result']);
        $this->assertSame('pending', $this->reload($doc, 'documents')['status']);
        $this->assertSame('draft', $this->reload($other, 'documents')['status'], 'Ett annat utkast ska inte påverkas');
        $this->assertSame(2, $this->invitesSent((int) $doc['id']), 'En inbjudan per undertecknare, ingen ytterligare avgift');
        $this->assertSame(2, $this->signRequestMails());

        $payment = PaymentService::activeForDocument((int) $doc['id']);
        $this->assertSame('completed', $payment['status']);
        $this->assertSame(1000, (int) $payment['amount_ore']);
        $this->assertSame('SEK', $payment['currency']);
        $this->assertSame('CAP-' . $payment['provider_order_id'], $payment['provider_capture_id']);
        $this->assertSame(58, (int) $payment['fee_ore']);
        $this->assertNotNull($payment['paid_at']);
    }

    public function testOneFlatPriceRegardlessOfNumberOfSigners(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user, null, 5);
        PaymentService::startCheckout($user, $doc);

        $this->assertSame('10.00', $this->paypal->lastCreateBody['purchase_units'][0]['amount']['value']);
        $this->assertSame('SEK', $this->paypal->lastCreateBody['purchase_units'][0]['amount']['currency_code']);
    }

    public function testNoDocumentContentOrPersonalDataIsSentToPayPal(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);

        $body = json_encode($this->paypal->lastCreateBody, JSON_UNESCAPED_UNICODE);
        foreach (['Hemligt avtal', 'avtal.pdf', 'Undertecknare', 'signer1@example.se', '19900101', $user['email'], $user['name'], $doc['public_id']] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "'$secret' får inte skickas till PayPal");
        }
        $payment = PaymentService::activeForDocument((int) $doc['id']);
        $this->assertStringContainsString($payment['reference'], $body, 'Bara den opaka interna referensen skickas');
    }

    public function testWrongAmountIsRejectedAndDocumentStaysDraft(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->paypal->captureAmountOverride = '1.00';

        $result = $this->payFully($user, $doc);

        $this->assertSame('failed', $result['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
        $this->assertSame(0, $this->invitesSent((int) $doc['id']));
        $this->assertSame('failed', Db::one('SELECT status FROM payments')['status']);
    }

    public function testWrongCurrencyIsRejected(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->paypal->captureCurrencyOverride = 'EUR';

        $result = $this->payFully($user, $doc);

        $this->assertSame('failed', $result['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
    }

    public function testPaymentToWrongMerchantIsRejected(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->orders[$orderId]['purchase_units'][0]['payee']['merchant_id'] = 'ANNAN-SALJARE';
        $this->paypal->approve($orderId);

        $result = PaymentService::handleReturn($user, $orderId);

        $this->assertSame('failed', $result['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
    }

    public function testOrderForAnotherLocalPaymentIsRejected(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->orders[$orderId]['purchase_units'][0]['reference_id'] = 'NAGON-ANNANS-REF';
        $this->paypal->approve($orderId);

        $this->assertSame('failed', PaymentService::handleReturn($user, $orderId)['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
    }

    public function testRedirectBackWithoutApprovalIsNotProofOfPayment(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);

        // Köparen skickas till return-url utan att ha godkänt något hos PayPal.
        $result = PaymentService::handleReturn($user, $this->paypal->lastOrderId());

        $this->assertSame('failed', $result['result']);
        $this->assertSame(0, $this->paypal->captureCalls);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
    }

    public function testAnotherUserCannotUseOrPayForSomeoneElsesPayment(): void
    {
        $owner = $this->makeUser('paid');
        $intruder = $this->makeUser('paid');
        $doc = $this->makeDocument($owner);
        PaymentService::startCheckout($owner, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        $payment = PaymentService::activeForDocument((int) $doc['id']);

        foreach ([
            fn () => PaymentService::handleReturn($intruder, $orderId),
            fn () => PaymentService::handleCancel($intruder, $payment['reference']),
            fn () => PaymentService::startCheckout($intruder, $doc),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Åtkomst till annans betalning skulle nekas');
            } catch (HttpError $e) {
                $this->assertContains($e->getCode(), [403, 404]);
            }
        }
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
        $this->assertSame(0, $this->paypal->captureCalls);
    }

    public function testAdminCannotPayForAnotherUsersDocument(): void
    {
        $owner = $this->makeUser('paid');
        $admin = $this->makeUser('free', 'admin');
        $doc = $this->makeDocument($owner);

        $this->expectException(HttpError::class);
        PaymentService::startCheckout($admin, $doc);
    }

    public function testUnverifiedEmailCannotPay(): void
    {
        $user = $this->makeUser('paid', 'uploader', false);
        $doc = $this->makeDocument($user);

        $this->expectException(PaymentException::class);
        PaymentService::startCheckout($user, $doc);
    }

    public function testCancelledPaymentCanBeResumedWithoutDuplicates(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $firstPayment = PaymentService::activeForDocument((int) $doc['id']);

        $cancelled = PaymentService::handleCancel($user, $firstPayment['reference']);
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertNull(PaymentService::activeForDocument((int) $doc['id']));
        $this->assertSame('draft', $this->reload($doc, 'documents')['status'], 'Utkastet ligger kvar');

        $result = $this->payFully($user, $this->reload($doc, 'documents'));

        $this->assertSame('paid', $result['result']);
        $this->assertSame(2, $this->paymentCount((int) $doc['id']), 'Ett avbrutet och ett genomfört försök');
        $this->assertSame(1, (int) Db::one("SELECT COUNT(*) AS n FROM payments WHERE status = 'completed'")['n']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
    }

    public function testReturningToDraftReusesTheExistingOrder(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);

        $first = PaymentService::startCheckout($user, $doc);
        $second = PaymentService::startCheckout($user, $doc);

        $this->assertSame($first['url'], $second['url']);
        $this->assertSame(1, $this->paypal->createCalls, 'Ingen ny order för samma utkast');
        $this->assertSame(1, $this->paymentCount());
    }

    public function testDoubleClickCreatesOnlyOnePayment(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);

        // Två samtidiga begäranden: den andra hittar den första redan innan ordern är sparad.
        $payment = (new \ReflectionMethod(PaymentService::class, 'createLocalPayment'))->invoke(null, $user, $doc);
        $again = (new \ReflectionMethod(PaymentService::class, 'createLocalPayment'))->invoke(null, $user, $doc);

        $this->assertSame($payment['id'], $again['id']);
        $this->assertSame(1, $this->paymentCount());
    }

    public function testDatabaseRefusesTwoActivePaymentsForOneDocument(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);

        $this->expectException(\PDOException::class);
        Db::run(
            "INSERT INTO payments (reference, user_id, document_id, request_id, amount_ore, currency, status, active_document_id, created_at, status_changed_at)
             VALUES ('XXXXXXXXXXXXXXXX', ?, ?, 'rrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrr', 1000, 'SEK', 'pending', ?, NOW(), NOW())",
            [$user['id'], $doc['id'], $doc['id']]
        );
    }

    public function testConcurrentCaptureIsClaimedOnlyOnce(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        // En annan process håller redan capture-låset.
        Db::run('UPDATE payments SET capturing_at = ?', [Db::now()]);

        $result = PaymentService::handleReturn($user, $orderId);

        $this->assertSame('processing', $result['result']);
        $this->assertSame(0, $this->paypal->captureCalls, 'Ingen dubbel capture medan en annan pågår');
        $this->assertSame(0, $this->invitesSent((int) $doc['id']));
    }

    public function testReloadingTheReturnPageNeverChargesOrSendsTwice(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->payFully($user, $doc);
        $orderId = $this->paypal->lastOrderId();

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('paid', PaymentService::handleReturn($user, $orderId)['result']);
        }

        $this->assertSame(1, $this->paypal->captureCalls);
        $this->assertSame(1, $this->paymentCount());
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
    }

    public function testPaidDocumentNeverNeedsANewPaymentOnRevisit(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->payFully($user, $doc);
        $orders = $this->paypal->createCalls;

        $result = PaymentService::startCheckout($user, $this->reload($doc, 'documents'));

        $this->assertSame('paid', $result['result']);
        $this->assertSame($orders, $this->paypal->createCalls);
        $this->assertSame(1, $this->paymentCount());
    }

    public function testCaptureTimeoutLeavesOutcomeUnknownUntilConfirmed(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        $this->paypal->captureTimesOutAfterSuccess = true;

        $result = PaymentService::handleReturn($user, $orderId);

        $this->assertSame('processing', $result['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status'], 'Aktivera inte på okänt utfall');
        $this->assertSame(1, $this->paymentCount());

        // Nästa kontroll läser den verkliga orderstatusen hos PayPal innan något nytt skapas.
        $this->paypal->captureTimesOutAfterSuccess = false;
        $again = PaymentService::startCheckout($user, $this->reload($doc, 'documents'));

        $this->assertSame('paid', $again['result']);
        $this->assertSame(1, $this->paypal->createCalls, 'Ingen ny order skapades');
        $this->assertSame(1, $this->paymentCount());
        $this->assertSame('pending', $this->reload($doc, 'documents')['status']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
    }

    public function testDeclinedPaymentFailsAndUserCanTryAgain(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        $this->paypal->failCapture = new PayPalException('nekad', 422, 'INSTRUMENT_DECLINED');

        $this->assertSame('failed', PaymentService::handleReturn($user, $orderId)['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);

        $this->paypal->failCapture = null;
        $retry = PaymentService::startCheckout($user, $this->reload($doc, 'documents'));
        $this->assertSame('redirect', $retry['result'], 'Användaren kan försöka igen med en ny order');
        $this->assertSame(2, $this->paypal->createCalls);
    }

    public function testExpiredOrderIsReplacedAfterCheckingTheExistingOne(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $this->paypal->orders[$this->paypal->lastOrderId()]['status'] = 'VOIDED';

        $result = PaymentService::startCheckout($user, $doc);

        $this->assertSame('redirect', $result['result']);
        $this->assertSame(2, $this->paypal->createCalls);
        $this->assertSame(1, (int) Db::one("SELECT COUNT(*) AS n FROM payments WHERE status = 'cancelled'")['n']);
    }

    public function testPayPalUnavailableWhileStartingDoesNotCreateDuplicates(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->paypal->failAll = new PayPalException('timeout', 0, '', '', true);

        $this->assertSame('processing', PaymentService::startCheckout($user, $doc)['result']);
        $this->assertSame('processing', PaymentService::startCheckout($user, $doc)['result']);
        $this->assertSame(1, $this->paymentCount());

        $this->paypal->failAll = null;
        $this->assertSame('redirect', PaymentService::startCheckout($user, $doc)['result']);
        $this->assertSame(1, $this->paypal->createCalls);
        $this->assertSame(1, $this->paymentCount());
    }

    public function testPaymentIsDisabledWhenFeatureIsOffForDraftsToo(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->configure('payments.enabled', false);

        $this->expectException(PaymentException::class);
        PaymentService::startCheckout($user, $doc);
    }

    public function testPriceIsFrozenOnTheOrderWhenCreated(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);

        $this->configure('payments.price_ore', 5000);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        $result = PaymentService::handleReturn($user, $orderId);

        $this->assertSame('paid', $result['result'], 'Prishöjning påverkar inte en redan skapad order');
        $this->assertSame(1000, (int) PaymentService::activeForDocument((int) $doc['id'])['amount_ore']);

        $next = $this->makeDocument($user);
        PaymentService::startCheckout($user, $next);
        $this->assertSame('50.00', $this->paypal->lastCreateBody['purchase_units'][0]['amount']['value'], 'Nya ordrar får nya priset');
    }

    public function testDiscardingDraftWithoutPaymentsDeletesItAndTheFile(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $file = \Signera\Documents::originalPath($doc);
        $this->assertFileExists($file);

        \Signera\Documents::discardDraft($doc);

        $this->assertNull(\Signera\Documents::find((int) $doc['id']));
        $this->assertFileDoesNotExist($file);
    }

    public function testDiscardingDraftWithPaymentAttemptsKeepsTheHistory(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);

        \Signera\Documents::discardDraft($doc);

        $this->assertSame('cancelled', $this->reload($doc, 'documents')['status']);
        $this->assertSame(1, $this->paymentCount());
    }
}
