<?php

namespace App\Support;

/**
 * Money is stored as integers in micro-units: the amount × 1,000,000 ($0.169080 → 169080, $10.99 → 10990000).
 * Conversions use string arithmetic (bcmath), never floats.
 */
final class Money
{
    public const SCALE = 1_000_000;

    public const DECIMALS = 6;

    /**
     * "0.169080000" → 169080. Digits beyond the 6th decimal are rounded UP to the next whole micro-unit
     * ("0.0629275" → 62928), so a price is never under-counted.
     */
    public static function fromDecimal(string $decimal): int
    {
        $scaled = bcmul($decimal, (string) self::SCALE, 12);
        $whole = bcadd($scaled, '0', 0); // truncates towards zero

        return (int) (bccomp($scaled, $whole, 12) === 1 ? bcadd($whole, '1', 0) : $whole);
    }

    /**
     * Add a markup: 68910 + 25% → 86138 (86137.5 rounded up to the next whole micro-unit). Integer math only.
     * Defaults to config('app.markup_percent').
     */
    public static function withMarkup(int $micros, ?int $percent = null): int
    {
        $percent ??= (int) config('app.markup_percent', 25);
        $numerator = $micros * (100 + $percent);

        return intdiv($numerator, 100) + ($numerator % 100 > 0 ? 1 : 0);
    }

    /**
     * 169080 → "0.169080".
     */
    public static function toDecimal(int $micros): string
    {
        return bcdiv((string) $micros, (string) self::SCALE, self::DECIMALS);
    }
}
