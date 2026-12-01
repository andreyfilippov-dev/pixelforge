<?php

namespace App\Services\Pixelforge\Data;

final readonly class GenerationUsage
{
    public function __construct(
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public int $totalTokens,
    ) {}

    /**
     * @param  array<string, int>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            inputTextTokens: (int) ($data['input_text_tokens'] ?? 0),
            inputImageTokens: (int) ($data['input_image_tokens'] ?? 0),
            outputTokens: (int) ($data['output_tokens'] ?? 0),
            reasoningTokens: (int) ($data['reasoning_tokens'] ?? 0),
            totalTokens: (int) ($data['total_tokens'] ?? 0),
        );
    }

    /**
     * @return array{input_text_tokens: int, input_image_tokens: int, output_tokens: int, reasoning_tokens: int, total_tokens: int}
     */
    public function toArray(): array
    {
        return [
            'input_text_tokens' => $this->inputTextTokens,
            'input_image_tokens' => $this->inputImageTokens,
            'output_tokens' => $this->outputTokens,
            'reasoning_tokens' => $this->reasoningTokens,
            'total_tokens' => $this->totalTokens,
        ];
    }
}
