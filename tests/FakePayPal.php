<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Payments\PayPalApi;
use Signera\Payments\PayPalException;

/** PayPal-ersättning för tester. Inga nätverksanrop. Beter sig som Orders v2 i de delar appen använder. */
final class FakePayPal implements PayPalApi
{
    /** @var array<string, array> */
    public array $orders = [];
    /** @var array<string, string> request-id => order-id */
    private array $byRequest = [];
    public int $createCalls = 0;
    public int $captureCalls = 0;
    public int $getCalls = 0;
    public array $lastCreateBody = [];

    public bool $webhookValid = true;
    public ?PayPalException $failAll = null;
    public ?PayPalException $failCapture = null;
    /** Betalningen går igenom hos PayPal men svaret når aldrig oss. */
    public bool $captureTimesOutAfterSuccess = false;
    public ?string $captureAmountOverride = null;
    public ?string $captureCurrencyOverride = null;
    public string $captureStatus = 'COMPLETED';
    private int $seq = 0;

    public function createOrder(array $body, string $requestId): array
    {
        $this->check();
        if (isset($this->byRequest[$requestId])) {
            return $this->orders[$this->byRequest[$requestId]]; // idempotent
        }
        $this->createCalls++;
        $this->lastCreateBody = $body;
        $id = 'ORDER' . (++$this->seq);
        $unit = $body['purchase_units'][0];
        $this->orders[$id] = [
            'id' => $id,
            'status' => 'PAYER_ACTION_REQUIRED',
            'purchase_units' => [[
                'reference_id' => $unit['reference_id'],
                'amount' => $unit['amount'],
                'payee' => ['merchant_id' => 'MERCHANT1'],
            ]],
            'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=' . $id]],
        ];
        $this->byRequest[$requestId] = $id;
        return $this->orders[$id];
    }

    public function getOrder(string $orderId): array
    {
        $this->check();
        $this->getCalls++;
        return $this->orders[$orderId] ?? throw new PayPalException('not found', 404, 'RESOURCE_NOT_FOUND');
    }

    public function captureOrder(string $orderId, string $requestId): array
    {
        $this->check();
        $this->captureCalls++;
        if ($this->failCapture !== null) {
            throw $this->failCapture;
        }
        $order = &$this->orders[$orderId];
        if ($order['status'] === 'COMPLETED') {
            throw new PayPalException('already', 422, 'ORDER_ALREADY_CAPTURED');
        }
        if ($order['status'] !== 'APPROVED') {
            throw new PayPalException('not approved', 422, 'ORDER_NOT_APPROVED');
        }
        $amount = $order['purchase_units'][0]['amount'];
        $order['status'] = 'COMPLETED';
        $order['purchase_units'][0]['payments']['captures'][0] = [
            'id' => 'CAP-' . $orderId,
            'status' => $this->captureStatus,
            'amount' => [
                'currency_code' => $this->captureCurrencyOverride ?? $amount['currency_code'],
                'value' => $this->captureAmountOverride ?? $amount['value'],
            ],
            'seller_receivable_breakdown' => ['paypal_fee' => ['currency_code' => 'SEK', 'value' => '0.58']],
        ];
        if ($this->captureTimesOutAfterSuccess) {
            throw new PayPalException('timeout', 0, '', '', true);
        }
        return $order;
    }

    public function verifyWebhook(array $headers, string $rawBody): bool
    {
        return $this->webhookValid;
    }

    /** Köparen godkänner ordern hos PayPal. */
    public function approve(string $orderId): void
    {
        $this->orders[$orderId]['status'] = 'APPROVED';
    }

    public function lastOrderId(): string
    {
        return array_key_last($this->orders);
    }

    private function check(): void
    {
        if ($this->failAll !== null) {
            throw $this->failAll;
        }
    }
}
