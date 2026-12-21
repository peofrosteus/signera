<?php
declare(strict_types=1);

namespace Signera\Payments;

use Signera\App;

/**
 * Betalningsinställningar. Miljövariabler (PAYPAL_*, PAYMENTS_ENABLED, ...) har företräde
 * framför motsvarande värden under 'payments' i config/config.php.
 */
final class Config
{
    public static function enabled(): bool
    {
        return filter_var(self::get('PAYMENTS_ENABLED', 'payments.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** 'sandbox' eller 'live'. Allt annat tolkas som sandbox. */
    public static function mode(): string
    {
        return strtolower((string) self::get('PAYPAL_MODE', 'payments.paypal.mode', 'sandbox')) === 'live' ? 'live' : 'sandbox';
    }

    public static function clientId(): string
    {
        return (string) self::get('PAYPAL_CLIENT_ID', 'payments.paypal.client_id', '');
    }

    public static function clientSecret(): string
    {
        return (string) self::get('PAYPAL_CLIENT_SECRET', 'payments.paypal.client_secret', '');
    }

    public static function webhookId(): string
    {
        return (string) self::get('PAYPAL_WEBHOOK_ID', 'payments.paypal.webhook_id', '');
    }

    /** Valfritt: säljarens merchant-id. Om satt kontrolleras mottagaren på varje order. */
    public static function merchantId(): string
    {
        return (string) self::get('PAYPAL_MERCHANT_ID', 'payments.paypal.merchant_id', '');
    }

    /** Pris per signeringsärende i minsta valutaenhet (öre). */
    public static function priceOre(): int
    {
        return max(0, (int) self::get('PRICE_PER_DOCUMENT_ORE', 'payments.price_ore', 1000));
    }

    public static function currency(): string
    {
        return strtoupper((string) self::get('PAYMENT_CURRENCY', 'payments.currency', 'SEK'));
    }

    public static function isPayPalConfigured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    private static function get(string $env, string $configKey, mixed $default): mixed
    {
        $fromEnv = getenv($env);
        if ($fromEnv !== false && $fromEnv !== '') {
            return $fromEnv;
        }
        return App::config($configKey, $default);
    }
}
