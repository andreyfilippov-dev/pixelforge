<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\ImageGenerationManager;
use App\Services\Pixelforge\GenerationStatus;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /generations — the signed-in user's generations, served from the orders table.
 *
 * Query: status (queued|processing|succeeded|failed), cursor (next_cursor of the previous page).
 */
class GenerationHistoryController extends Controller
{
    private const PAGE_SIZE = 20;

    public function __invoke(Request $request, ImageGenerationManager $generations): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(GenerationStatus::class)],
            'cursor' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();

        // Fallback for missed webhooks: refresh unfinished generations from Pixelforge (throttled).
        $generations->syncPending($user);

        $orders = $user->orders()
            ->whereNotNull('generation_id') // sent to and accepted by Pixelforge
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('generation_status', $status))
            ->when($validated['cursor'] ?? null, fn ($query, $cursor) => $query->where('id', '<', $cursor))
            ->orderByDesc('id')
            ->limit(self::PAGE_SIZE + 1)
            ->get();

        $hasMore = $orders->count() > self::PAGE_SIZE;
        $orders = $orders->take(self::PAGE_SIZE);

        return response()->json([
            'data' => $orders->map($this->present(...))->values(),
            'next_cursor' => $hasMore ? (string) $orders->last()->id : null,
        ]);
    }

    /**
     * Prices are what the user pays, as integers in micro-units (× 1,000,000).
     *
     * @return array<string, mixed>
     */
    private function present(Order $order): array
    {
        $imageAvailable = $order->image_url && $order->image_url_expires_at?->isFuture();

        return [
            'id' => $order->generation_id,
            'order_id' => $order->id,
            'status' => $order->generation_status,
            'prompt' => $order->prompt,
            'size' => $order->size,
            'quality' => $order->quality,
            'reference_images' => count($order->reference_images ?? []),
            'image_url' => $imageAvailable ? $order->image_url : null,
            'image_expired' => $order->image_url !== null && ! $imageAvailable,
            'total_tokens' => $order->usage['total_tokens'] ?? null,
            'estimated_price' => $order->estimated_price !== null ? Money::withMarkup($order->estimated_price) : null,
            'price' => $order->status === OrderStatus::Completed || $order->status === OrderStatus::Failed ? $order->user_price : null,
            'error' => $order->error_message,
            'created_at' => $order->created_at?->toIso8601String(),
            'completed_at' => $order->completed_at?->toIso8601String(),
        ];
    }
}
