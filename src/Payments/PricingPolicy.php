<?php
declare(strict_types=1);

namespace Signera\Payments;

/**
 * Enda platsen där priset för ett signeringsärende bestäms.
 * Priset sparas på betalningen när ordern skapas, så senare prisändringar påverkar den inte.
 * Här kan dokumentpaket, rabattkoder eller organisationskonton kopplas in senare.
 */
final class PricingPolicy
{
    /** @return array{amount_ore: int, currency: string} */
    public static function quote(array $user, array $document): array
    {
        return ['amount_ore' => Config::priceOre(), 'currency' => Config::currency()];
    }
}
