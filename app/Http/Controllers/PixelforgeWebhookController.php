<?php

namespace App\Http\Controllers;

use App\Services\ImageGenerationManager;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * POST /webhooks/pixelforge — receives Pixelforge webhooks (generation.processing / succeeded / failed, ping).
 *
 * Verifies the signature against the raw body, deduplicates by event id, never moves a generation
 * backwards, and answers 204 quickly (any 2xx within 10 s counts as delivered; anything else is retried).
 *
 * @see https://pixelforge.promptedit.dev/docs#webhooks
 */
class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, ImageGenerationManager $generations): Response
    {
        // Verify against the raw body, before any JSON decoding.
        $payload = $request->getContent();

        if (! WebhookSignature::verify($payload, $request->header('Pixelforge-Signature'), (string) config('services.pixelforge.webhook_secret'))) {
            abort(400, 'Invalid Pixelforge signature.');
        }

        $event = json_decode($payload, true);

        if (! is_array($event)) {
            abort(400, 'Invalid payload.');
        }

        Log::debug('Pixelforge webhook received', [
            'event' => $event['id'] ?? $request->header('Pixelforge-Event-Id'),
            'type' => $event['type'] ?? $request->header('Pixelforge-Event-Type'),
            'attempt' => (int) $request->header('Pixelforge-Delivery-Attempt', '1'),
        ]);

        $generations->handleWebhookEvent($event);

        return response()->noContent();
    }
}
