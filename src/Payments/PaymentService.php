<?php
declare(strict_types=1);

namespace Signera\Payments;

use Signera\App;
use Signera\Db;
use Signera\Documents;
use Signera\HttpError;

/**
 * All betalningslogik. Allt som avgör pris, status och behörighet sker här på serversidan.
 *
 * Statusmodell (payments.status):
 *   pending   lokal order skapad, väntar på att köparen godkänner hos PayPal
 *   approved  köparen har godkänt, capture pågår eller är obekräftad
 *   completed capture verifierad (belopp, valuta, order, mottagare) och ärendet aktiverat
 *   failed / cancelled / refunded / reversed
 * Dokumentets egen status (documents.status) är fristående: draft -> pending -> completed ...
 */
final class PaymentService
{
    private const CAPTURE_CLAIM_SECONDS = 60;

    private static ?PayPalApi $api = null;

    /** Ersätter PayPal-klienten, används i tester. */
    public static function useApi(?PayPalApi $api): void
    {
        self::$api = $api;
    }

    public static function api(): PayPalApi
    {
        return self::$api ??= PayPalClient::fromConfig();
    }

    /** Måste nya ärenden från den här användaren betalas? Enbart serverns konfiguration och användarens kategori avgör. */
    public static function requiredFor(array $user): bool
    {
        return Config::enabled() && ($user['tier'] ?? 'paid') !== 'free';
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM payments WHERE id = ?', [$id]);
    }

    public static function findByOrderId(string $orderId): ?array
    {
        return Db::one("SELECT * FROM payments WHERE provider = 'paypal' AND provider_order_id = ?", [$orderId]);
    }

    public static function findByCaptureId(string $captureId): ?array
    {
        return Db::one("SELECT * FROM payments WHERE provider = 'paypal' AND provider_capture_id = ?", [$captureId]);
    }

    public static function findByReference(string $reference): ?array
    {
        return Db::one('SELECT * FROM payments WHERE reference = ?', [$reference]);
    }

    /** Pågående eller genomförd betalning för ett ärende. */
    public static function activeForDocument(int $documentId): ?array
    {
        return Db::one('SELECT * FROM payments WHERE active_document_id = ?', [$documentId]);
    }

    // ---------------------------------------------------------------- Start av betalning

    /**
     * Startar (eller återupptar) betalningen för ett utkast.
     *
     * @return array{result: string, url?: string, message?: string}
     *   result: 'redirect' (skicka till PayPal, url), 'paid' (klart), 'processing' (väntar på PayPal), 'failed'
     */
    public static function startCheckout(array $user, array $document): array
    {
        self::assertCanPay($user, $document);
        $documentId = (int) $document['id'];

        // Bara utkast kan betalas. Ett redan aktiverat ärende ska aldrig kräva ny betalning (t.ex. vid omladdning).
        if ($document['status'] !== 'draft') {
            return ['result' => 'paid'];
        }

        $payment = self::activeForDocument($documentId);
        if ($payment === null) {
            $payment = self::createLocalPayment($user, $document);
        }
        return self::advance($payment);
    }

    private static function assertCanPay(array $user, array $document): void
    {
        if ((int) $document['created_by'] !== (int) $user['id']) {
            throw new HttpError(403);
        }
        if ((int) $document['payment_required'] !== 1) {
            throw new HttpError(400, 'Ärendet kräver ingen betalning.');
        }
        if ($document['status'] === 'draft' && empty($user['email_verified_at'])) {
            throw new PaymentException('Verifiera din e-postadress innan du skickar ärenden för signering.');
        }
        if ($document['status'] === 'draft') {
            if (!Config::enabled()) {
                throw new PaymentException('Betalning är inte tillgänglig just nu. Försök igen senare.');
            }
            if (!Config::isPayPalConfigured()) {
                error_log('Betalning: PAYPAL_CLIENT_ID/SECRET saknas men betalning är aktiverad.');
                throw new PaymentException('Betalning är tillfälligt otillgänglig. Försök igen senare.');
            }
        }
    }

    private static function createLocalPayment(array $user, array $document): array
    {
        $quote = PricingPolicy::quote($user, $document);
        $now = Db::now();
        try {
            $id = Db::insert('payments', [
                'reference' => strtoupper(bin2hex(random_bytes(8))),
                'user_id' => $user['id'],
                'document_id' => $document['id'],
                'provider' => 'paypal',
                'request_id' => bin2hex(random_bytes(16)),
                'amount_ore' => $quote['amount_ore'],
                'currency' => $quote['currency'],
                'status' => 'pending',
                'active_document_id' => $document['id'],
                'created_at' => $now,
                'status_changed_at' => $now,
            ]);
        } catch (\PDOException $e) {
            // Samtidig begäran (t.ex. dubbelklick) hann före: använd den betalningen.
            $existing = self::activeForDocument((int) $document['id']);
            if ($existing === null) {
                throw $e;
            }
            return $existing;
        }
        return self::find($id);
    }

    /** För en aktiv betalning framåt så långt det går och returnerar vad användaren ska se. */
    private static function advance(array $payment): array
    {
        if ($payment['status'] === 'completed') {
            self::activate($payment);
            return ['result' => 'paid'];
        }

        try {
            if ($payment['provider_order_id'] === null) {
                return self::createOrderAt($payment);
            }
            return self::reconcile($payment, true);
        } catch (PayPalException $e) {
            return self::handleGatewayFailure($e, 'Betalningen kunde inte startas');
        }
    }

    /** Skapar PayPal-ordern. Samma PayPal-Request-Id vid omförsök ger samma order, så inga dubbletter uppstår. */
    private static function createOrderAt(array $payment): array
    {
        $order = self::api()->createOrder(self::orderBody($payment), 'ord-' . $payment['request_id']);
        $orderId = (string) ($order['id'] ?? '');
        if ($orderId === '') {
            throw new PayPalException('PayPal returnerade ingen order.');
        }
        Db::run('UPDATE payments SET provider_order_id = ? WHERE id = ? AND provider_order_id IS NULL', [$orderId, $payment['id']]);
        $payment = self::find((int) $payment['id']);
        if ($payment['provider_order_id'] !== $orderId) {
            throw new PayPalException('Orderns id stämmer inte med den sparade.');
        }
        return self::redirectFor($order);
    }

    /** Orderkropp mot PayPal. Innehåller bara en opak intern referens, aldrig dokumentuppgifter eller personuppgifter. */
    private static function orderBody(array $payment): array
    {
        $reference = (string) $payment['reference'];
        return [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $reference,
                'custom_id' => $reference,
                'invoice_id' => $reference,
                'description' => 'Signeringsärende ' . $reference,
                'amount' => [
                    'currency_code' => (string) $payment['currency'],
                    'value' => Money::toDecimalString((int) $payment['amount_ore']),
                ],
            ]],
            'payment_source' => [
                'paypal' => [
                    'experience_context' => [
                        'brand_name' => (string) App::config('app_name', 'Signera'),
                        'locale' => 'sv-SE',
                        'landing_page' => 'LOGIN',
                        'shipping_preference' => 'NO_SHIPPING',
                        'user_action' => 'PAY_NOW',
                        'return_url' => App::url('payments/return'),
                        'cancel_url' => App::url('payments/cancel?ref=' . $reference),
                    ],
                ],
            ],
        ];
    }

    /** @return array{result: string, url?: string, message?: string} */
    private static function redirectFor(array $order): array
    {
        foreach ((array) ($order['links'] ?? []) as $link) {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true) && self::isPayPalUrl((string) ($link['href'] ?? ''))) {
                return ['result' => 'redirect', 'url' => (string) $link['href']];
            }
        }
        throw new PayPalException('PayPal returnerade ingen länk för att godkänna betalningen.');
    }

    public static function isPayPalUrl(string $url): bool
    {
        return (bool) preg_match('#^https://www\.(sandbox\.)?paypal\.com/#', $url);
    }

    // ---------------------------------------------------------------- Avstämning mot PayPal

    /**
     * Läser ordern hos PayPal och agerar på dess verkliga status. Används vid retur, omförsök och webhooks.
     * En omdirigering till vår return-url är aldrig bevis i sig: bara PayPals svar räknas.
     *
     * @return array{result: string, url?: string, message?: string}
     */
    public static function reconcile(array $payment, bool $allowRedirect = false): array
    {
        if ($payment['provider_order_id'] === null) {
            return ['result' => 'failed', 'message' => 'Betalningen är inte startad.'];
        }
        try {
            $order = self::api()->getOrder((string) $payment['provider_order_id']);
        } catch (PayPalException $e) {
            if ($e->httpStatus === 404) {
                return self::restartIfNeeded($payment, $allowRedirect);
            }
            throw $e;
        }

        $status = (string) ($order['status'] ?? '');
        switch ($status) {
            case 'COMPLETED':
                return self::settle($payment, $order);
            case 'APPROVED':
                return self::capture($payment);
            case 'CREATED':
            case 'PAYER_ACTION_REQUIRED':
                if ($allowRedirect) {
                    return self::redirectFor($order);
                }
                return ['result' => 'failed', 'message' => 'Betalningen genomfördes inte. Du kan försöka igen.'];
            case 'VOIDED':
                return self::restartIfNeeded($payment, $allowRedirect);
            default:
                return ['result' => 'processing', 'message' => 'Vi väntar på bekräftelse från PayPal.'];
        }
    }

    /** Ordern har gått ut eller annullerats: avsluta den lokala betalningen och börja om med en ny (aldrig om något är genomfört). */
    private static function restartIfNeeded(array $payment, bool $allowRedirect): array
    {
        if (in_array($payment['status'], ['completed', 'refunded', 'reversed'], true)) {
            return ['result' => 'paid'];
        }
        self::setStatus((int) $payment['id'], 'cancelled');
        $document = Documents::find((int) $payment['document_id']);
        if (!$allowRedirect || $document === null || $document['status'] !== 'draft') {
            return ['result' => 'failed', 'message' => 'Betalningen avbröts eller gick ut. Du kan försöka igen.'];
        }
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$payment['user_id']]);
        $fresh = self::createLocalPayment($user, $document);
        return self::createOrderAt($fresh);
    }

    /** Genomför capture (en gång åt gången) och verifierar resultatet. */
    private static function capture(array $payment): array
    {
        $now = time();
        try {
            $claimed = Db::run(
                "UPDATE payments SET capturing_at = ?, status = 'approved', active_document_id = document_id, status_changed_at = ?
                 WHERE id = ? AND status IN ('pending', 'approved', 'cancelled')
                   AND (capturing_at IS NULL OR capturing_at < ?)",
                [date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), $payment['id'], date('Y-m-d H:i:s', $now - self::CAPTURE_CLAIM_SECONDS)]
            )->rowCount();
        } catch (\PDOException) {
            // Ett annat aktivt betalningsförsök finns för ärendet.
            return ['result' => 'failed', 'message' => 'Det finns redan en annan pågående betalning för ärendet.'];
        }

        if ($claimed === 0) {
            $current = self::find((int) $payment['id']);
            if ($current['status'] === 'completed') {
                self::activate($current);
                return ['result' => 'paid'];
            }
            return ['result' => 'processing', 'message' => 'Betalningen behandlas. Vänta en stund.'];
        }

        try {
            $order = self::api()->captureOrder((string) $payment['provider_order_id'], 'cap-' . $payment['request_id']);
            return self::settle(self::find((int) $payment['id']), $order);
        } catch (PayPalException $e) {
            if ($e->unknownOutcome) {
                // Okänt utfall (timeout): rör inte betalningen. Webhooken eller nästa kontroll avgör.
                error_log('Betalning: capture med okänt utfall för ' . $payment['reference'] . ': ' . $e->getMessage());
                return ['result' => 'processing', 'message' => 'Vi väntar på bekräftelse från PayPal.'];
            }
            if ($e->errorName === 'ORDER_ALREADY_CAPTURED') {
                return self::settle(self::find((int) $payment['id']), self::api()->getOrder((string) $payment['provider_order_id']));
            }
            if ($e->errorName === 'ORDER_NOT_APPROVED') {
                return ['result' => 'failed', 'message' => 'Betalningen godkändes inte hos PayPal. Du kan försöka igen.'];
            }
            error_log('Betalning: capture misslyckades för ' . $payment['reference'] . ': ' . $e->getMessage());
            self::setStatus((int) $payment['id'], 'failed');
            return ['result' => 'failed', 'message' => 'Betalningen nekades av PayPal. Du kan försöka igen.'];
        } finally {
            Db::run('UPDATE payments SET capturing_at = NULL WHERE id = ?', [$payment['id']]);
        }
    }

    /**
     * Verifierar en PayPal-order mot den lokala betalningen och slutför den vid godkänt resultat.
     * Kontrollerar orderns identitet, referens, mottagare, belopp, valuta och capture-status.
     */
    private static function settle(array $payment, array $order): array
    {
        $units = $order['purchase_units'] ?? [];
        $unit = is_array($units) && count($units) === 1 ? $units[0] : null;
        $captures = $unit['payments']['captures'] ?? [];
        $capture = $captures[0] ?? null;

        $problem = null;
        if (($order['id'] ?? null) !== $payment['provider_order_id']) {
            $problem = 'order-id';
        } elseif ($unit === null || !hash_equals((string) $payment['reference'], (string) ($unit['reference_id'] ?? ''))) {
            $problem = 'referens';
        } elseif (Config::merchantId() !== '' && ($unit['payee']['merchant_id'] ?? '') !== Config::merchantId()) {
            $problem = 'mottagare';
        } elseif (!is_array($capture) || count($captures) !== 1) {
            $problem = 'capture saknas';
        } elseif (($capture['amount']['currency_code'] ?? '') !== $payment['currency']) {
            $problem = 'valuta';
        } elseif (Money::parseToOre($capture['amount']['value'] ?? null) !== (int) $payment['amount_ore']) {
            $problem = 'belopp';
        }

        if ($problem !== null) {
            error_log(sprintf('Betalning: avvisade order för %s (%s)', $payment['reference'], $problem));
            if ($payment['status'] !== 'completed') {
                self::setStatus((int) $payment['id'], 'failed');
            }
            return ['result' => 'failed', 'message' => 'Betalningen kunde inte verifieras. Kontakta oss om pengar har dragits.'];
        }

        switch ((string) ($capture['status'] ?? '')) {
            case 'COMPLETED':
                return self::complete($payment, $capture);
            case 'PENDING':
                // Capture är skapad men inte slutförd (t.ex. riskgranskning). PAYMENT.CAPTURE.COMPLETED avgör.
                self::setStatus((int) $payment['id'], 'approved');
                return ['result' => 'processing', 'message' => 'PayPal granskar betalningen. Vi skickar ärendet så snart den är bekräftad.'];
            case 'DECLINED':
            case 'FAILED':
                self::setStatus((int) $payment['id'], 'failed');
                return ['result' => 'failed', 'message' => 'Betalningen nekades. Du kan försöka igen.'];
            case 'REFUNDED':
            case 'PARTIALLY_REFUNDED':
                return ['result' => 'paid'];
            default:
                return ['result' => 'processing', 'message' => 'Vi väntar på bekräftelse från PayPal.'];
        }
    }

    private static function complete(array $payment, array $capture): array
    {
        $captureId = (string) ($capture['id'] ?? '');
        if ($captureId === '') {
            return ['result' => 'failed', 'message' => 'Betalningen kunde inte verifieras.'];
        }
        $fee = Money::parseToOre($capture['seller_receivable_breakdown']['paypal_fee']['value'] ?? null);

        try {
            Db::transaction(function () use ($payment, $captureId, $fee) {
                $row = Db::one('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$payment['id']]);
                if (in_array($row['status'], ['completed', 'refunded', 'reversed'], true)) {
                    return; // redan behandlad
                }
                $now = Db::now();
                Db::run(
                    "UPDATE payments SET status = 'completed', provider_capture_id = ?, fee_ore = ?, paid_at = ?,
                            status_changed_at = ?, capturing_at = NULL, active_document_id = document_id WHERE id = ?",
                    [$captureId, $fee, $now, $now, $payment['id']]
                );
            });
        } catch (\PDOException $e) {
            // Unik begränsning: samma capture-id eller ett annat aktivt ärende. Aktivera aldrig i det läget.
            error_log('Betalning: kunde inte slutföra ' . $payment['reference'] . ': ' . $e->getMessage());
            return ['result' => 'failed', 'message' => 'Betalningen kunde inte registreras. Kontakta oss om pengar har dragits.'];
        }

        self::activate(self::find((int) $payment['id']));
        return ['result' => 'paid'];
    }

    /** Aktiverar ärendet för en genomförd betalning. Idempotent. */
    private static function activate(array $payment): void
    {
        if ($payment['status'] !== 'completed') {
            return;
        }
        Documents::activate((int) $payment['document_id'], 'Betalning ' . $payment['reference']);
    }

    // ---------------------------------------------------------------- Retur, avbrott

    /**
     * Köparen skickas tillbaka från PayPal. Bara betalningens ägare får agera, och bara PayPals svar räknas.
     *
     * @return array{result: string, message?: string, payment?: array}
     */
    public static function handleReturn(array $user, string $orderId): array
    {
        $payment = $orderId !== '' ? self::findByOrderId($orderId) : null;
        if ($payment === null || (int) $payment['user_id'] !== (int) $user['id']) {
            throw new HttpError(404);
        }
        try {
            $result = self::reconcile($payment, false);
        } catch (PayPalException $e) {
            $result = self::handleGatewayFailure($e, 'Vi kunde inte bekräfta betalningen');
        }
        return $result + ['payment' => $payment];
    }

    /** Köparen avbröt hos PayPal. Utkastet ligger kvar och kan betalas senare. */
    public static function handleCancel(array $user, string $reference): ?array
    {
        $payment = self::findByReference($reference);
        if ($payment === null || (int) $payment['user_id'] !== (int) $user['id']) {
            throw new HttpError(404);
        }
        if (in_array($payment['status'], ['pending', 'approved'], true) && $payment['provider_capture_id'] === null) {
            self::setStatus((int) $payment['id'], 'cancelled');
        }
        return self::find((int) $payment['id']);
    }

    /** Statusändring som också håller active_document_id i takt (en aktiv betalning per ärende). */
    public static function setStatus(int $id, string $status): void
    {
        $active = in_array($status, ['pending', 'approved', 'completed'], true);
        $now = Db::now();
        Db::run(
            'UPDATE payments SET status = ?, status_changed_at = ?, active_document_id = ' . ($active ? 'document_id' : 'NULL') . ' WHERE id = ?',
            [$status, $now, $id]
        );
    }

    /** @return array{result: string, message: string} */
    private static function handleGatewayFailure(PayPalException $e, string $prefix): array
    {
        error_log('PayPal: ' . $e->getMessage());
        if ($e->unknownOutcome || $e->httpStatus === 0 || $e->httpStatus === 401) {
            return ['result' => 'processing', 'message' => $prefix . ' just nu eftersom PayPal inte svarar. Inget har dragits i onödan: försök igen om en stund.'];
        }
        return ['result' => 'failed', 'message' => $prefix . '. Försök igen, eller kontakta oss om felet kvarstår.'];
    }

    // ---------------------------------------------------------------- Webhooks

    /**
     * Tar emot en webhook-förfrågan: verifierar PayPals signatur innan något behandlas.
     * @param array<string, string> $headers
     * @return array{0: int, 1: string} [HTTP-status, meddelande]
     */
    public static function receiveWebhook(array $headers, string $rawBody): array
    {
        if (Config::webhookId() === '' || !Config::isPayPalConfigured()) {
            return [503, 'webhook ej konfigurerad'];
        }
        try {
            $valid = self::api()->verifyWebhook($headers, $rawBody);
        } catch (\Throwable $e) {
            error_log('Webhook-verifiering: ' . $e->getMessage());
            return [500, 'kunde inte verifiera']; // PayPal försöker igen
        }
        if (!$valid) {
            return [401, 'ogiltig signatur'];
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            return [400, 'ogiltig json'];
        }
        try {
            self::handleWebhook($event);
        } catch (\Throwable $e) {
            error_log('Webhook-hantering: ' . $e->getMessage());
            return [500, 'fel vid hantering'];
        }
        return [200, 'ok'];
    }

    /**
     * Behandlar en redan signaturverifierad webhook. Händelser dedupliceras på event-id.
     * Kastar vid tillfälliga fel så att anroparen svarar 5xx och PayPal försöker igen.
     */
    public static function handleWebhook(array $event): void
    {
        $eventId = (string) ($event['id'] ?? '');
        $type = (string) ($event['event_type'] ?? '');
        if ($eventId === '' || $type === '') {
            return;
        }

        $inserted = Db::run(
            'INSERT IGNORE INTO webhook_events (event_id, event_type, received_at) VALUES (?, ?, ?)',
            [mb_substr($eventId, 0, 64), mb_substr($type, 0, 64), Db::now()]
        )->rowCount();
        if ($inserted === 0) {
            $seen = Db::one('SELECT processed_at FROM webhook_events WHERE event_id = ?', [$eventId]);
            if ($seen !== null && $seen['processed_at'] !== null) {
                return; // dubblett, redan behandlad
            }
        }

        $resource = (array) ($event['resource'] ?? []);
        try {
            self::dispatchWebhook($type, $resource);
        } catch (PayPalException $e) {
            error_log('Webhook ' . $type . ': ' . $e->getMessage());
            throw $e;
        }
        Db::run('UPDATE webhook_events SET processed_at = ? WHERE event_id = ?', [Db::now(), $eventId]);
    }

    private static function dispatchWebhook(string $type, array $resource): void
    {
        switch ($type) {
            case 'CHECKOUT.ORDER.APPROVED':
                $payment = self::findByOrderId((string) ($resource['id'] ?? ''));
                break;
            case 'PAYMENT.CAPTURE.COMPLETED':
            case 'PAYMENT.CAPTURE.DENIED':
            case 'PAYMENT.CAPTURE.PENDING':
                $orderId = (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? '');
                $payment = ($orderId !== '' ? self::findByOrderId($orderId) : null)
                    ?? self::findByCaptureId((string) ($resource['id'] ?? ''));
                break;
            case 'PAYMENT.CAPTURE.REFUNDED':
                self::recordRefund($resource);
                return;
            case 'PAYMENT.CAPTURE.REVERSED':
                $payment = self::findByCaptureId((string) ($resource['id'] ?? ''));
                if ($payment !== null && $payment['status'] !== 'reversed') {
                    self::setStatus((int) $payment['id'], 'reversed');
                }
                return;
            default:
                return; // andra händelser behövs inte
        }
        if ($payment === null) {
            return; // inte vår betalning
        }
        // Läs alltid om ordern från PayPal: webhookens innehåll är bara en signal.
        self::reconcile($payment, false);
    }

    /** Återbetalning. Idempotent via unik provider_refund_id. Ändrar aldrig dokument eller signeringsbevis. */
    private static function recordRefund(array $refund): void
    {
        $refundId = (string) ($refund['id'] ?? '');
        $captureId = '';
        foreach ((array) ($refund['links'] ?? []) as $link) {
            if (($link['rel'] ?? '') === 'up' && preg_match('#/captures/([A-Za-z0-9_-]+)#', (string) ($link['href'] ?? ''), $m)) {
                $captureId = $m[1];
            }
        }
        $payment = $captureId !== '' ? self::findByCaptureId($captureId) : null;
        $ore = Money::parseToOre($refund['amount']['value'] ?? null);
        if ($payment === null || $refundId === '' || $ore === null || ($refund['amount']['currency_code'] ?? '') !== $payment['currency']) {
            return;
        }

        Db::transaction(function () use ($payment, $refundId, $ore) {
            Db::run(
                'INSERT IGNORE INTO payment_refunds (payment_id, provider_refund_id, amount_ore, created_at) VALUES (?, ?, ?, ?)',
                [$payment['id'], $refundId, $ore, Db::now()]
            );
            $total = (int) Db::one('SELECT COALESCE(SUM(amount_ore), 0) AS n FROM payment_refunds WHERE payment_id = ?', [$payment['id']])['n'];
            $full = $total >= (int) $payment['amount_ore'];
            Db::run(
                'UPDATE payments SET refunded_ore = ?, status = IF(? AND status = \'completed\', \'refunded\', status),
                        status_changed_at = ?, active_document_id = IF(? AND status = \'completed\', NULL, active_document_id) WHERE id = ?',
                [$total, $full ? 1 : 0, Db::now(), $full ? 1 : 0, $payment['id']]
            );
        });
    }
}
