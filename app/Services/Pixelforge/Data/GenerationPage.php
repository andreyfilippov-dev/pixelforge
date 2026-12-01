<?php

namespace App\Services\Pixelforge\Data;

final readonly class GenerationPage
{
    /**
     * @param  list<Generation>  $data
     */
    public function __construct(
        public array $data,
        public bool $hasMore,
        public ?string $nextCursor,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            data: array_map(fn (array $item) => Generation::fromArray($item), $payload['data'] ?? []),
            hasMore: (bool) ($payload['has_more'] ?? false),
            nextCursor: $payload['next_cursor'] ?? null,
        );
    }
}
