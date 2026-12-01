<?php

namespace App\Services\Pixelforge\Data;

/**
 * GET /v1/pricing (https://pixelforge.promptedit.dev/docs#pricing-and-token-usage).
 */
final readonly class Pricing
{
    /**
     * @param  array<string, string>  $rates  USD per 1M tokens, exact decimal strings
     * @param  array<string, mixed>  $tokens  token counting rules (per_reference_image, output, reasoning, ...)
     */
    public function __construct(
        public string $currency,
        public string $unit,
        public array $rates,
        public array $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            currency: (string) ($payload['currency'] ?? 'usd'),
            unit: (string) ($payload['unit'] ?? 'per_1m_tokens'),
            rates: array_map('strval', (array) ($payload['rates'] ?? [])),
            tokens: (array) ($payload['tokens'] ?? []),
        );
    }

    /**
     * The documented GET /v1/pricing payload.
     *
     * @return array{object: string, currency: string, unit: string, rates: array<string, string>, tokens: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'object' => 'pricing',
            'currency' => $this->currency,
            'unit' => $this->unit,
            'rates' => $this->rates,
            'tokens' => $this->tokens,
        ];
    }
}
