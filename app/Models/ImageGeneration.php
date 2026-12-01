<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\Data\Generation;
use App\Services\Pixelforge\GenerationStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImageGeneration extends Model
{
    use HasFactory;

    /** Local status before Pixelforge has confirmed the generation. */
    public const STATUS_SUBMITTING = 'submitting';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reference_images' => 'array',
            'usage' => 'array',
            'rates' => 'array',
            'image_url_expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'attempt' => 'integer',
            'request_data' => 'array',
            'response_data' => 'array',
            'estimated_price' => 'integer',
            'real_price' => 'integer',
            'user_price' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Accepted by Pixelforge but not finished yet.
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNotNull('generation_id')
            ->whereIn('status', [GenerationStatus::Queued->value, GenerationStatus::Processing->value]);
    }

    public function remoteStatus(): ?GenerationStatus
    {
        return GenerationStatus::tryFrom($this->status);
    }

    public function isFinal(): bool
    {
        return (bool) $this->remoteStatus()?->isFinal();
    }

    /**
     * Apply a snapshot of the generation from the API or a webhook.
     *
     * Updates can arrive late, twice or out of order, so a generation never moves backwards
     * (e.g. a retried "processing" event after "succeeded") and final states are never overwritten.
     */
    public function applyRemote(Generation $remote): bool
    {
        // The row is reused for retries: updates about an older attempt (e.g. a late webhook for the generation
        // that failed) are ignored. Generations without the attempt in their metadata belong to attempt 1.
        if ((int) ($remote->metadata['attempt'] ?? 1) !== (int) ($this->attempt ?? 1)) {
            return false;
        }

        $current = $this->remoteStatus();

        if ($current && ($current->isFinal() || $remote->status->rank() < $current->rank())) {
            return false;
        }

        // Final outcome prices (failed generations aren't billed); also stored on the order below.
        $succeeded = $remote->status === GenerationStatus::Succeeded;
        $realPrice = $remote->status->isFinal()
            ? ($succeeded && $remote->usage ? Money::fromDecimal(CostCalculator::cost($remote->usage, $remote->rates)) : 0)
            : null;

        $this->fill([
            'generation_id' => $remote->id,
            'response_data' => $remote->raw ?: $this->response_data,
            'status' => $remote->status->value,
            'image_url' => $remote->imageUrl,
            'image_url_expires_at' => $remote->imageUrlExpiresAt,
            'usage' => $remote->usage?->toArray(),
            'rates' => $remote->rates ?: $this->rates,
            'error_code' => $remote->errorCode,
            'error_message' => $remote->errorMessage,
            'completed_at' => $remote->completedAt,
            'last_synced_at' => now(),
            'real_price' => $realPrice,
            'user_price' => $realPrice === null ? null : Money::withMarkup($realPrice),
        ])->save();

        if ($this->order) {
            // Copy the generation's data onto the order (the generations list is served from orders).
            $order = [
                'generation_id' => $remote->id,                 // generation.id from Pixelforge
                'response_data' => $remote->raw ?: null,         // Pixelforge's latest response, as received
                'generation_status' => $remote->status->value,
                'image_url' => $remote->imageUrl,
                'image_url_expires_at' => $remote->imageUrlExpiresAt,
                'usage' => $remote->usage?->toArray(),
                'rates' => $remote->rates ?: $this->order->rates,
                'error_code' => $remote->errorCode,
                'error_message' => $remote->errorMessage,
                'completed_at' => $remote->completedAt,
            ];

            // Final outcome: order status and prices (failed generations aren't billed).
            if ($remote->status->isFinal()) {
                $order += [
                    'status' => $succeeded ? OrderStatus::Completed : OrderStatus::Failed,
                    'real_price' => $this->real_price,  // what Pixelforge charges us
                    'user_price' => $this->user_price,  // what the user pays (+ markup), fixed from now on
                ];
            }

            $this->order->update($order);
        }

        return true;
    }
}
