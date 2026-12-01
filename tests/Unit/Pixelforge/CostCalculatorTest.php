<?php

namespace Tests\Unit\Pixelforge;

use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\Data\GenerationUsage;
use App\Services\Pixelforge\Data\Pricing;
use PHPUnit\Framework\TestCase;

class CostCalculatorTest extends TestCase
{
    private const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    public function test_cost_of_the_documented_succeeded_generation(): void
    {
        $usage = new GenerationUsage(12, 765, 6450, 3184, 10411);

        // (12×5 + 765×10 + 6450×40 + 3184×12.5) / 1M
        $this->assertSame('0.305510000', CostCalculator::cost($usage, self::RATES));
    }

    public function test_cost_is_exact_for_single_tokens(): void
    {
        $this->assertSame('0.000001000', CostCalculator::cost(['output_tokens' => 1], ['output_tokens' => '1.00']));
        $this->assertSame('0.000000000', CostCalculator::cost([], self::RATES));
    }

    public function test_max_cost_matches_the_documented_worked_example(): void
    {
        $pricing = Pricing::fromArray([
            'rates' => self::RATES,
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => ['high' => ['1536x1024' => 6450]],
                'reasoning' => ['high' => ['min' => 1000, 'max' => 8000]],
            ],
        ]);

        // 400-char prompt, 2 reference images, high 1536x1024 → $0.373875
        $this->assertSame('0.373875000', CostCalculator::maxCost($pricing, str_repeat('a', 400), '1536x1024', 'high', 2));
    }
}
