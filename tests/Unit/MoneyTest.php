<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    #[DataProvider('decimals')]
    public function test_decimal_to_micro_units(string $decimal, int $micros): void
    {
        $this->assertSame($micros, Money::fromDecimal($decimal));
    }

    public static function decimals(): array
    {
        return [
            'docs example' => ['0.169080000', 169_080],
            'top-up' => ['10.99', 10_990_000],
            'whole' => ['25', 25_000_000],
            'one micro-unit' => ['0.000001', 1],
            'zero' => ['0.000000000', 0],
            'fraction of a micro-unit rounds up' => ['0.0629275', 62_928],
            'tiny fraction rounds up' => ['0.000000001', 1],
            'exact 9 decimals' => ['0.305510000', 305_510],
        ];
    }

    public function test_micro_units_to_decimal(): void
    {
        $this->assertSame('0.169080', Money::toDecimal(169_080));
        $this->assertSame('10.748082', Money::toDecimal(10_748_082));
        $this->assertSame('-0.251918', Money::toDecimal(-251_918));
    }

    #[DataProvider('markups')]
    public function test_markup_is_added_and_rounded_up(int $micros, int $percent, int $expected): void
    {
        $this->assertSame($expected, Money::withMarkup($micros, $percent));
    }

    public static function markups(): array
    {
        return [
            'exact' => [62_840, 25, 78_550],
            'half rounds up' => [68_910, 25, 86_138],    // 86137.5
            'quarter rounds up' => [69_045, 25, 86_307], // 86306.25
            'docs example' => [169_080, 25, 211_350],
            'zero (failed generation)' => [0, 25, 0],
            'no markup' => [62_928, 0, 62_928],
            'other markup' => [100_000, 10, 110_000],
        ];
    }
}
