<?php
declare(strict_types=1);

namespace Signera\Payments;

/** Det av PayPals REST-API (Orders v2 och webhooks) som applikationen använder. Möjliggör mockning i tester. */
interface PayPalApi
{
    /** POST /v2/checkout/orders */
    public function createOrder(array $body, string $requestId): array;

    /** GET /v2/checkout/orders/{id} */
    public function getOrder(string $orderId): array;

    /** POST /v2/checkout/orders/{id}/capture */
    public function captureOrder(string $orderId, string $requestId): array;

    /**
     * Verifierar en webhook via PayPals verify-webhook-signature.
     * @param array<string, string> $headers t.ex. 'paypal-transmission-id' => '...'
     */
    public function verifyWebhook(array $headers, string $rawBody): bool;
}
