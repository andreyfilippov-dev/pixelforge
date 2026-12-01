<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Data\GenerationUsage;
use App\Services\Pixelforge\Data\Pricing;
use BackedEnum;

/**
 * Exact USD costs from token counts and per-1M-token rates (decimal strings, bcmath — never floats).
 * Results are decimal strings with 9 places, like the API's cost_usd, e.g. "0.373875000".
 *
 * @see https://pixelforge.promptedit.dev/docs#pricing-and-token-usage
 */
final class CostCalculator
{
    private const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /**
     * Cost of a finished generation from its usage and the rates it was billed at.
     *
     * @param  GenerationUsage|array<string, int>  $usage
     * @param  array<string, string>  $rates
     */
    public static function cost(GenerationUsage|array $usage, array $rates): string
    {
        $tokens = $usage instanceof GenerationUsage ? $usage->toArray() : $usage;

        $total = '0';
        foreach (self::TOKEN_TYPES as $type) {
            $total = bcadd($total, bcmul((string) (int) ($tokens[$type] ?? 0), (string) ($rates[$type] ?? '0'), 12), 12);
        }

        return bcdiv($total, '1000000', 9);
    }

    /**
     * The most a generation can cost before it runs (max text tokens and max reasoning tokens),
     * e.g. to reserve that amount from a user's balance up front.
     */
    public static function maxCost(Pricing $pricing, string $prompt, string|BackedEnum $size, string|BackedEnum $quality, int $referenceImages = 0): string
    {
        $size = $size instanceof BackedEnum ? $size->value : $size;
        $quality = $quality instanceof BackedEnum ? $quality->value : $quality;
        $rules = $pricing->tokens;

        $charsPerToken = (int) ($rules['characters_per_text_token'] ?? 4);
        $variance = (string) ($rules['text_token_variance'] ?? '0');
        $estimatedText = (int) ceil(mb_strlen($prompt) / $charsPerToken);

        return self::cost([
            'input_text_tokens' => self::ceil(bcmul((string) $estimatedText, bcadd('1', $variance, 6), 6)),
            'input_image_tokens' => (int) ($rules['per_reference_image'] ?? 765) * $referenceImages,
            'output_tokens' => (int) ($rules['output'][$quality][$size] ?? 0),
            'reasoning_tokens' => (int) ($rules['reasoning'][$quality]['max'] ?? 0),
        ], $pricing->rates);
    }

    private static function ceil(string $decimal): int
    {
        $whole = bcadd($decimal, '0', 0);

        return (int) (bccomp($decimal, $whole, 6) === 1 ? bcadd($whole, '1', 0) : $whole);
    }
}
