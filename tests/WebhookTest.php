<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Db;
use Signera\Payments\PayPalClient;
use Signera\Payments\PaymentService;

/** Scenario 9 och 10 samt webhook-driven slutföring och återbetalning. */
final class WebhookTest extends TestCase
{
    private function event(string $id, string $type, array $resource): array
    {
        return ['id' => $id, 'event_type' => $type, 'resource' => $resource];
    }

    private function approvedOrderFor(array $user, array $doc): string
    {
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        return $orderId;
    }

    public function testInvalidSignatureIsRejectedAndNothingIsProcessed(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $orderId = $this->approvedOrderFor($user, $doc);
        $this->paypal->webhookValid = false;
        $body = json_encode($this->event('WH-1', 'CHECKOUT.ORDER.APPROVED', ['id' => $orderId]));

        [$status] = PaymentService::receiveWebhook([], $body);

        $this->assertSame(401, $status);
        $this->assertSame(0, $this->paypal->captureCalls);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
        $this->assertSame(0, (int) Db::one('SELECT COUNT(*) AS n FROM webhook_events')['n']);
    }

    public function testForgedWebhookCannotMarkAnOrderPaid(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        PaymentService::startCheckout($user, $doc);
        $orderId = $this->paypal->lastOrderId(); // aldrig godkänd hos PayPal

        // Även en korrekt signerad händelse är bara en signal: ordern läses om hos PayPal.
        PaymentService::handleWebhook($this->event('WH-2', 'PAYMENT.CAPTURE.COMPLETED', [
            'id' => 'CAP-FEJK', 'supplementary_data' => ['related_ids' => ['order_id' => $orderId]],
        ]));

        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
        $this->assertSame(0, $this->invitesSent((int) $doc['id']));
    }

    public function testMalformedBodyIsRejected(): void
    {
        $this->assertSame(400, PaymentService::receiveWebhook([], '{inte json')[0]);
    }

    public function testWebhookWithoutConfiguredWebhookIdIsRefused(): void
    {
        $this->configure('payments.paypal.webhook_id', '');
        $this->assertSame(503, PaymentService::receiveWebhook([], '{}')[0]);
    }

    public function testRealClientRejectsMissingHeadersAndForeignCertUrlsWithoutNetwork(): void
    {
        $client = new PayPalClient('sandbox', 'id', 'secret', 'WH-TEST');
        $good = [
            'paypal-auth-algo' => 'SHA256withRSA',
            'paypal-cert-url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
            'paypal-transmission-id' => 'abc',
            'paypal-transmission-sig' => 'sig',
            'paypal-transmission-time' => '2026-12-21T10:00:00Z',
        ];
        $this->assertFalse($client->verifyWebhook([], '{"id":"x"}'));
        $this->assertFalse($client->verifyWebhook(array_diff_key($good, ['paypal-transmission-sig' => 1]), '{"id":"x"}'));
        $this->assertFalse($client->verifyWebhook($good, 'inte json'));
        $this->assertFalse($client->verifyWebhook(['paypal-cert-url' => 'https://evil.example/certs/1'] + $good, '{"id":"x"}'));
        $this->assertFalse($client->verifyWebhook(['paypal-cert-url' => 'http://api.paypal.com/certs/1'] + $good, '{"id":"x"}'));
        $this->assertFalse($client->verifyWebhook(['paypal-cert-url' => 'https://paypal.com.evil.example/c'] + $good, '{"id":"x"}'));
    }

    public function testPayPalErrorNamePrefersTheSpecificIssue(): void
    {
        $this->assertSame('ORDER_ALREADY_CAPTURED', PayPalClient::errorName([
            'name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']], 'debug_id' => 'x',
        ]));
        $this->assertSame('RESOURCE_NOT_FOUND', PayPalClient::errorName(['name' => 'RESOURCE_NOT_FOUND']));
        $this->assertSame('invalid_client', PayPalClient::errorName(['error' => 'invalid_client']));
        $this->assertSame('', PayPalClient::errorName([]));
    }

    public function testDuplicateWebhooksAreProcessedOnceAndSendOnce(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $orderId = $this->approvedOrderFor($user, $doc);
        $event = $this->event('WH-3', 'CHECKOUT.ORDER.APPROVED', ['id' => $orderId]);

        PaymentService::handleWebhook($event);
        PaymentService::handleWebhook($event);
        PaymentService::handleWebhook($event);

        $this->assertSame('pending', $this->reload($doc, 'documents')['status']);
        $this->assertSame(1, $this->paypal->captureCalls);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']), 'Upprepade webhooks ger inga dubbla utskick');
        $this->assertSame(2, $this->signRequestMails());
        $this->assertSame(1, (int) Db::one('SELECT COUNT(*) AS n FROM webhook_events')['n']);
    }

    public function testDifferentWebhookEventsForTheSamePaymentSendOnce(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $orderId = $this->approvedOrderFor($user, $doc);

        PaymentService::handleWebhook($this->event('WH-4', 'CHECKOUT.ORDER.APPROVED', ['id' => $orderId]));
        PaymentService::handleWebhook($this->event('WH-5', 'PAYMENT.CAPTURE.COMPLETED', [
            'id' => 'CAP-' . $orderId, 'supplementary_data' => ['related_ids' => ['order_id' => $orderId]],
        ]));
        PaymentService::handleReturn($user, $orderId);

        $this->assertSame(1, $this->paypal->captureCalls);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
    }

    public function testWebhookCompletesPaymentWhenTheBrowserWasClosed(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $orderId = $this->approvedOrderFor($user, $doc); // köparen godkände men kom aldrig tillbaka

        PaymentService::handleWebhook($this->event('WH-6', 'CHECKOUT.ORDER.APPROVED', ['id' => $orderId]));

        $this->assertSame('pending', $this->reload($doc, 'documents')['status']);
        $this->assertSame('completed', PaymentService::findByOrderId($orderId)['status']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
    }

    public function testDelayedCallbackIsCompletedByCaptureWebhook(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $orderId = $this->approvedOrderFor($user, $doc);
        $this->paypal->captureTimesOutAfterSuccess = true;
        $this->assertSame('processing', PaymentService::handleReturn($user, $orderId)['result']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);

        PaymentService::handleWebhook($this->event('WH-7', 'PAYMENT.CAPTURE.COMPLETED', [
            'id' => 'CAP-' . $orderId, 'supplementary_data' => ['related_ids' => ['order_id' => $orderId]],
        ]));

        $this->assertSame('pending', $this->reload($doc, 'documents')['status']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
        $this->assertSame(1, $this->paypal->captureCalls, 'Webhooken läser bara ordern, den capturar inte igen');
    }

    public function testWebhookForUnknownOrderIsIgnoredSafely(): void
    {
        PaymentService::handleWebhook($this->event('WH-8', 'CHECKOUT.ORDER.APPROVED', ['id' => 'OKAND']));
        PaymentService::handleWebhook($this->event('WH-9', 'SOMETHING.ELSE', []));
        $this->assertSame(0, $this->paypal->captureCalls);
    }

    public function testRefundIsRecordedOnceAndNeverTouchesTheSignedDocument(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->payFully($user, $doc);
        $payment = PaymentService::activeForDocument((int) $doc['id']);
        $refund = ['id' => 'REF-1', 'amount' => ['currency_code' => 'SEK', 'value' => '10.00'], 'links' => [
            ['rel' => 'up', 'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/' . $payment['provider_capture_id']],
        ]];

        PaymentService::handleWebhook($this->event('WH-10', 'PAYMENT.CAPTURE.REFUNDED', $refund));
        PaymentService::handleWebhook($this->event('WH-10', 'PAYMENT.CAPTURE.REFUNDED', $refund)); // dubblett
        PaymentService::handleWebhook($this->event('WH-11', 'PAYMENT.CAPTURE.REFUNDED', $refund)); // samma refund-id, ny händelse

        $row = PaymentService::find((int) $payment['id']);
        $this->assertSame('refunded', $row['status']);
        $this->assertSame(1000, (int) $row['refunded_ore'], 'Samma återbetalning räknas en gång');
        $this->assertSame('pending', $this->reload($doc, 'documents')['status'], 'Ärendet och dess signeringar rörs inte');
        $this->assertSame(2, (int) Db::one('SELECT COUNT(*) AS n FROM signers WHERE document_id = ?', [$doc['id']])['n']);
        $this->assertSame(1, (int) Db::one('SELECT COUNT(*) AS n FROM payment_refunds')['n']);
    }

    public function testPartialRefundKeepsPaymentCompleted(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->payFully($user, $doc);
        $payment = PaymentService::activeForDocument((int) $doc['id']);

        PaymentService::handleWebhook($this->event('WH-12', 'PAYMENT.CAPTURE.REFUNDED', [
            'id' => 'REF-2', 'amount' => ['currency_code' => 'SEK', 'value' => '4.00'],
            'links' => [['rel' => 'up', 'href' => '.../captures/' . $payment['provider_capture_id']]],
        ]));

        $row = PaymentService::find((int) $payment['id']);
        $this->assertSame('completed', $row['status']);
        $this->assertSame(400, (int) $row['refunded_ore']);
    }

    public function testReversalMarksPaymentButLeavesDocumentAlone(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $this->payFully($user, $doc);
        $payment = PaymentService::activeForDocument((int) $doc['id']);

        PaymentService::handleWebhook($this->event('WH-13', 'PAYMENT.CAPTURE.REVERSED', ['id' => $payment['provider_capture_id']]));

        $this->assertSame('reversed', PaymentService::find((int) $payment['id'])['status']);
        $this->assertSame('pending', $this->reload($doc, 'documents')['status']);
    }

    public function testRefundedPaymentCannotBeReopenedByLaterEvents(): void
    {
        $user = $this->makeUser('paid');
        $doc = $this->makeDocument($user);
        $orderId = $this->payFully($user, $doc)['payment']['provider_order_id'];
        $payment = PaymentService::activeForDocument((int) $doc['id']);
        PaymentService::handleWebhook($this->event('WH-14', 'PAYMENT.CAPTURE.REFUNDED', [
            'id' => 'REF-3', 'amount' => ['currency_code' => 'SEK', 'value' => '10.00'],
            'links' => [['rel' => 'up', 'href' => '.../captures/' . $payment['provider_capture_id']]],
        ]));

        PaymentService::handleWebhook($this->event('WH-15', 'PAYMENT.CAPTURE.COMPLETED', [
            'id' => $payment['provider_capture_id'], 'supplementary_data' => ['related_ids' => ['order_id' => $orderId]],
        ]));

        $this->assertSame('refunded', PaymentService::find((int) $payment['id'])['status']);
        $this->assertSame(2, $this->invitesSent((int) $doc['id']));
    }
}
