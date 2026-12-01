<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    /** Prices are integers in micro-units (× 1,000,000), see App\Support\Money. */
    protected $fillable = [
        'status', 'attempts', 'request_data', 'response_data', 'estimated_price', 'real_price', 'user_price',
        // The generation, as reported by Pixelforge (the list is served from these columns).
        'generation_id', 'generation_status', 'prompt', 'size', 'quality', 'reference_images',
        'image_url', 'image_url_expires_at', 'usage', 'rates', 'error_code', 'error_message', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'request_data' => 'array',
            'response_data' => 'array',
            'estimated_price' => 'integer',
            'real_price' => 'integer',
            'user_price' => 'integer',
            'attempts' => 'integer',
            'reference_images' => 'array',
            'usage' => 'array',
            'rates' => 'array',
            'image_url_expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // hashsum is the hash of the request content (prompt, size, quality, reference images), recomputed whenever
        // request_data changes. Headers and metadata (idempotency key, order id) are left out, so identical
        // requests get the same hash.
        static::saving(function (Order $order) {
            if ($order->isDirty('request_data') || $order->hashsum === null) {
                $order->hashsum = static::hashData(static::requestContent($order->request_data ?? []));
            }
        });
    }

    /**
     * The request content from request_data ({"headers": ..., "body": {...}}), in a fixed key order.
     *
     * @param  array<string, mixed>  $request
     * @return array{prompt: mixed, size: mixed, quality: mixed, reference_images: list<string>}
     */
    public static function requestContent(array $request): array
    {
        $body = $request['body'] ?? $request;

        return [
            'prompt' => $body['prompt'] ?? null,
            'size' => $body['size'] ?? null,
            'quality' => $body['quality'] ?? null,
            'reference_images' => $body['reference_images'] ?? [],
        ];
    }

    /**
     * hash('xxh3', ...) of the JSON (fixed flags, so the same content always gives the same hash).
     *
     * @param  array<string, mixed>  $data
     */
    public static function hashData(array $data): string
    {
        return hash('xxh3', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function imageGenerations(): HasMany
    {
        return $this->hasMany(ImageGeneration::class);
    }
}
