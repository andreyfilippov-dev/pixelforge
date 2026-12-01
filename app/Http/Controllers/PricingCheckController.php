<?php

namespace App\Http\Controllers;

use App\Services\Pixelforge\PixelforgeException;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /pricing/check — called when the user clicks "Generate".
 *
 * Re-reads GET /v1/pricing (bypassing the cache), compares it with the cached pricing and with the pricing
 * the page displayed (`pricing` in the body, may be older than the cache), and replaces the cache if it changed.
 * Response: {changed, pricing (current), previous (what the user saw, or the cached value)}.
 */
class PricingCheckController extends Controller
{
    public function __invoke(Request $request, PricingCache $cache): JsonResponse
    {
        $displayed = $request->validate(['pricing' => ['nullable', 'array']])['pricing'] ?? null;

        try {
            $result = $cache->refresh();
        } catch (PixelforgeException $e) {
            Log::warning('Could not check Pixelforge pricing', ['code' => $e->errorCode, 'status' => $e->httpStatus]);

            return response()->json(['error' => [
                'code' => 'pricing_unavailable',
                'message' => "We couldn't confirm the current price.",
            ]], 503);
        }

        $changedSinceDisplayed = $displayed !== null && ! PricingCache::same($result['pricing'], $displayed);

        return response()->json([
            'changed' => $result['changed'] || $changedSinceDisplayed,
            'pricing' => $result['pricing'],
            'previous' => $displayed ?? $result['previous'],
        ]);
    }
}
