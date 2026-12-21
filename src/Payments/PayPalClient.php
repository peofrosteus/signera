<?php
declare(strict_types=1);

namespace Signera\Payments;

/**
 * Minimal klient för PayPals officiella REST-API (OAuth 2.0 + Orders v2 + webhook-verifiering) över cURL.
 * Klienthemligheten skickas bara i Authorization-huvudet mot PayPal och loggas eller exponeras aldrig.
 */
final class PayPalClient implements PayPalApi
{
    private const BASE = [
        'sandbox' => 'https://api-m.sandbox.paypal.com',
        'live' => 'https://api-m.paypal.com',
    ];

    private ?string $token = null;
    private int $tokenExpires = 0;

    public function __construct(
        private readonly string $mode,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $webhookId,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(Config::mode(), Config::clientId(), Config::clientSecret(), Config::webhookId());
    }

    public function createOrder(array $body, string $requestId): array
    {
        return $this->request('POST', '/v2/checkout/orders', $body, ['PayPal-Request-Id: ' . $requestId, 'Prefer: return=representation']);
    }

    public function getOrder(string $orderId): array
    {
        return $this->request('GET', '/v2/checkout/orders/' . rawurlencode($orderId));
    }

    public function captureOrder(string $orderId, string $requestId): array
    {
        // Tom JSON-kropp krävs av PayPal. Request-Id gör anropet idempotent vid omförsök.
        return $this->request('POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', new \stdClass(), [
            'PayPal-Request-Id: ' . $requestId,
            'Prefer: return=representation',
        ]);
    }

    public function verifyWebhook(array $headers, string $rawBody): bool
    {
        $h = array_change_key_case($headers, CASE_LOWER);
        foreach (['paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time'] as $name) {
            if (($h[$name] ?? '') === '') {
                return false;
            }
        }
        if ($this->webhookId === '' || json_decode($rawBody) === null) {
            return false;
        }
        $certHost = (string) parse_url($h['paypal-cert-url'], PHP_URL_HOST);
        if (!str_starts_with($h['paypal-cert-url'], 'https://') || !preg_match('/(^|\.)paypal\.com$/', $certHost)) {
            return false;
        }

        // Händelsen skickas som exakt de bytes vi tog emot, eftersom signaturen gäller dem.
        $json = '{"auth_algo":' . json_encode($h['paypal-auth-algo'])
            . ',"cert_url":' . json_encode($h['paypal-cert-url'], JSON_UNESCAPED_SLASHES)
            . ',"transmission_id":' . json_encode($h['paypal-transmission-id'])
            . ',"transmission_sig":' . json_encode($h['paypal-transmission-sig'])
            . ',"transmission_time":' . json_encode($h['paypal-transmission-time'])
            . ',"webhook_id":' . json_encode($this->webhookId)
            . ',"webhook_event":' . $rawBody . '}';

        $response = $this->request('POST', '/v1/notifications/verify-webhook-signature', null, [], $json);
        return ($response['verification_status'] ?? '') === 'SUCCESS';
    }

    /** @param list<string> $extraHeaders */
    private function request(string $method, string $path, array|\stdClass|null $body = null, array $extraHeaders = [], ?string $rawJson = null): array
    {
        $json = $rawJson ?? ($body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null);
        $headers = array_merge(['Accept: application/json', 'Authorization: Bearer ' . $this->accessToken()], $extraHeaders);
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        return $this->send($method, self::BASE[$this->mode] . $path, $headers, $json);
    }

    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->tokenExpires - 30) {
            return $this->token;
        }
        $auth = 'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret);
        $response = $this->send('POST', self::BASE[$this->mode] . '/v1/oauth2/token', [
            'Accept: application/json',
            $auth,
            'Content-Type: application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials');

        if (empty($response['access_token'])) {
            throw new PayPalException('PayPal gav ingen åtkomsttoken.');
        }
        $this->token = (string) $response['access_token'];
        $this->tokenExpires = time() + (int) ($response['expires_in'] ?? 300);
        return $this->token;
    }

    /**
     * PayPal svarar ofta 422 UNPROCESSABLE_ENTITY med den egentliga orsaken i details[].issue
     * (t.ex. ORDER_ALREADY_CAPTURED). Den mer specifika orsaken används om den finns.
     */
    public static function errorName(array $data): string
    {
        $issue = $data['details'][0]['issue'] ?? null;
        if (is_string($issue) && $issue !== '') {
            return $issue;
        }
        return (string) ($data['name'] ?? ($data['error'] ?? ''));
    }

    /** @param list<string> $headers */
    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_errno($ch) !== 0 ? curl_error($ch) : '';
        curl_close($ch);

        if ($raw === false) {
            // Anropet kan ha nått PayPal innan förbindelsen föll: utfallet är okänt.
            throw new PayPalException('Kunde inte nå PayPal: ' . $curlError, 0, '', '', true);
        }
        $data = json_decode((string) $raw, true);
        $data = is_array($data) ? $data : [];
        if ($status >= 200 && $status < 300) {
            return $data;
        }
        $name = self::errorName($data);
        $debugId = (string) ($data['debug_id'] ?? '');
        throw new PayPalException(
            sprintf('PayPal svarade %d %s (debug_id %s)', $status, $name, $debugId),
            $status,
            $name,
            $debugId,
            $status >= 500 || $status === 429
        );
    }
}
