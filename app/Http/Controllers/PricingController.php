<?php

namespace App\Http\Controllers;

use App\Services\Pixelforge\PixelforgeException;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * GET /pricing — Pixelforge's current rates and token rules (GET /v1/pricing), served from the file cache.
 *
 * @see https://pixelforge.promptedit.dev/docs#pricing-and-token-usage
 */
class PricingController extends Controller
{
    public function __invoke(PricingCache $pricing): JsonResponse
    {
        try {
            return response()->json($pricing->get());
        } catch (PixelforgeException $e) {
            Log::warning('Could not fetch Pixelforge pricing', ['code' => $e->errorCode, 'status' => $e->httpStatus]);

            return response()
                ->json(['error' => [
                    'code' => 'pricing_unavailable',
                    'message' => 'Pricing is temporarily unavailable. Please try again shortly.',
                ]], 503)
                ->withHeaders($e->retryAfter ? ['Retry-After' => $e->retryAfter] : []);
        }
    }
}
