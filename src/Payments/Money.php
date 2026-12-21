<?php
declare(strict_types=1);

namespace Signera\Payments;

/** Belopp hanteras alltid som heltal i minsta valutaenhet (öre). Inga flyttal. */
final class Money
{
    /** 1000 => "10.00" (PayPals format). */
    public static function toDecimalString(int $ore): string
    {
        return intdiv($ore, 100) . '.' . str_pad((string) ($ore % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "10.00" => 1000. Returnerar null om strängen inte är ett giltigt belopp. */
    public static function parseToOre(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /** 1000, 'SEK' => "10,00 kr". */
    public static function format(int $ore, string $currency): string
    {
        $amount = number_format($ore / 100, 2, ',', "\u{00A0}");
        return $amount . "\u{00A0}" . ($currency === 'SEK' ? 'kr' : $currency);
    }
}
