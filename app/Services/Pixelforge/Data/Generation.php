<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\GenerationStatus;
use Carbon\CarbonImmutable;

/**
 * A Pixelforge generation object (https://pixelforge.promptedit.dev/docs#the-generation-object).
 */
final readonly class Generation
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<string, string>  $metadata
     * @param  array<string, string>  $rates  USD per 1M tokens, as exact decimal strings
     */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public string $prompt,
        public string $size,
        public string $quality,
        public array $referenceImages,
        public array $metadata,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?GenerationUsage $usage,
        public array $rates,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
        /** True when the API answered with Idempotent-Replayed: true (an existing generation was returned). */
        public bool $replayed = false,
        /** The generation object exactly as Pixelforge returned it. */
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, bool $replayed = false): self
    {
        return new self(
            id: (string) $data['id'],
            status: GenerationStatus::from((string) $data['status']),
            prompt: (string) ($data['prompt'] ?? ''),
            size: (string) ($data['size'] ?? ''),
            quality: (string) ($data['quality'] ?? ''),
            referenceImages: array_values($data['reference_images'] ?? []),
            metadata: (array) ($data['metadata'] ?? []),
            imageUrl: $data['image_url'] ?? null,
            imageUrlExpiresAt: self::date($data['image_url_expires_at'] ?? null),
            usage: isset($data['usage']) ? GenerationUsage::fromArray($data['usage']) : null,
            rates: array_map('strval', (array) ($data['rates'] ?? [])),
            errorCode: $data['error']['code'] ?? null,
            errorMessage: $data['error']['message'] ?? null,
            createdAt: self::date($data['created_at'] ?? null),
            startedAt: self::date($data['started_at'] ?? null),
            completedAt: self::date($data['completed_at'] ?? null),
            replayed: $replayed,
            raw: $data,
        );
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value) : null;
    }
}
