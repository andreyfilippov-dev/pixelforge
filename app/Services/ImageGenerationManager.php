<?php

namespace App\Services;

use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use App\Enums\OrderStatus;
use App\Models\ImageGeneration;
use App\Models\Order;
use App\Models\User;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\Data\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use App\Services\Pixelforge\PricingCache;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Starts image generations with Pixelforge, lists them, and keeps the local image_generations table in sync
 * (from webhooks, and from list results as a fallback).
 */
class ImageGenerationManager
{
    /** Don't ask the API about the same pending generation more often than this (seconds). */
    private const int SYNC_INTERVAL = 5;

    /**
     * Prompts that may be sent repeatedly despite the duplicate check: Pixelforge's test keywords
     * (https://pixelforge.promptedit.dev/docs#testing), when the whole prompt is the keyword.
     */
    public const DUPLICATE_ALLOWED_PROMPTS = ['[blocked]', '[overloaded]', '[fail]', '[succeed]', '[slow]', '[duplicate]'];

    /** Whether the prompt is exactly one of DUPLICATE_ALLOWED_PROMPTS (ignoring surrounding spaces and letter case). */
    public static function allowsDuplicates(string $prompt): bool
    {
        return in_array(mb_strtolower(trim($prompt)), self::DUPLICATE_ALLOWED_PROMPTS, true);
    }

    /** A generation row's outcome, restored if a retry is refused. */
    private const OUTCOME_COLUMNS = [
        'attempt', 'status', 'generation_id', 'image_url', 'image_url_expires_at', 'usage',
        'error_code', 'error_message', 'completed_at', 'real_price', 'user_price', 'last_synced_at',
    ];

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly PricingCache $pricing,
    ) {}

    /**
     * Start a generation for $user. Idempotent per $idempotencyKey: submitting the same key again
     * (double click, browser retry, retry after a timeout) returns the same generation and never bills twice.
     *
     * @param  array{prompt: string, size: ImageSize, quality: ImageQuality, reference_images: list<string>}  $payload
     *
     * @throws PixelforgeException
     * @throws \InvalidArgumentException when the key belongs to another user
     */
    public function start(User $user, array $payload, string $idempotencyKey): ImageGeneration
    {
        $content = [
            'prompt' => $payload['prompt'],
            'size' => $payload['size']->value,
            'quality' => $payload['quality']->value,
            'reference_images' => $payload['reference_images'],
        ];

        // A re-submit of the same form (same key) continues with its generation and order.
        [$generation, $idempotencyKey] = $this->findSubmission($user, $content, $idempotencyKey);

        if ($generation?->generation_id) {
            return $generation; // already accepted by Pixelforge
        }

        // New submission: the order first (after the duplicate check), then its generation row — every generation
        // belongs to an order. The order exists before Pixelforge is called, even if the call fails.
        if (! $generation) {
            $order = $this->recordOrder($user, $content);
            $generation = $this->createGeneration($user, $order, $content, $idempotencyKey);
        }

        $order = $generation->order;

        try {
            // Same as metadata.order_id: a retry of this submission reuses the order, so it sends the same key.
            $remote = $this->sendToProvider($order, $generation, $this->idempotencyKeyFor($order));
        } catch (PixelforgeException $e) {
            // No response: the generation may exist. Keep the row so a retry with the same key replays it.
            // Any other error means nothing was created, so drop the local row.
            if (! $e->isAmbiguous()) {
                $generation->delete();
                $order->update(['status' => OrderStatus::Rejected]);
            }

            throw $e;
        }

        $order->update(['status' => OrderStatus::Submitted]);
        $generation->applyRemote($remote);

        return $generation;
    }

    /**
     * Create the order for a new submission: data = the request content (prompt, size, quality, reference images),
     * hashsum = hash('xxh3', data). Refuses if the user already has an active order with the same hashsum,
     * so the same request isn't sent twice — except for prompts that are exactly one of Pixelforge's test keywords.
     * Check + insert run under a per-user lock (no race on double clicks).
     *
     * @param  array{prompt: string, size: string, quality: string, reference_images: list<string>}  $data
     *
     * @throws DuplicateOrderException
     * @throws InsufficientBalanceException
     * @throws PriceUnavailableException
     */
    private function recordOrder(User $user, array $data): Order
    {
        $hashsum = Order::hashData($data);
        $estimate = $this->estimateCost($data);

        // One lock per user: the duplicate and balance checks and the insert can't interleave with another submit.
        return Cache::lock("orders:user:{$user->id}", 10)->block(5, function () use ($user, $data, $hashsum, $estimate) {
            // Pixelforge's test keywords (e.g. "[fail]") may be sent again and again; any other request only once.
            $existing = self::allowsDuplicates($data['prompt']) ? null : $user->orders()
                ->where('hashsum', $hashsum)
                ->whereIn('status', OrderStatus::active())
                ->latest('id')
                ->first();

            if ($existing) {
                throw new DuplicateOrderException($existing);
            }

            $this->ensureAffordable($user, $estimate);

            return $user->orders()->create([
                'status' => OrderStatus::Pending,
                'request_data' => ['body' => $data], // the full request (headers, metadata) is logged when it's sent
                'estimated_price' => $estimate,
                'prompt' => $data['prompt'],
                'size' => $data['size'],
                'quality' => $data['quality'],
                'reference_images' => $data['reference_images'],
            ]);
        });
    }

    /**
     * The Idempotency-Key for an order's first request: the order id (optionally prefixed per environment).
     * Retries use the failed generation's id instead, see retry().
     */
    public function idempotencyKeyFor(Order $order): string
    {
        return config('services.pixelforge.idempotency_prefix', '').$order->id;
    }

    /**
     * Retry a failed generation. Pixelforge always creates a new generation (the failed one is final), but locally
     * the same row is reused: its attempt number goes up and it takes the new generation's id and status.
     * The Idempotency-Key is the failed generation's id (order.generation_id): unique per failed generation,
     * while the order id would replay the failed generation.
     *
     * @throws PixelforgeException when Pixelforge refuses the retry (the row/order then stay failed)
     * @throws InsufficientBalanceException|PriceUnavailableException when the retry can't be afforded/checked
     * @throws \LogicException when the order isn't a failed generation
     */
    public function retry(Order $order): Order
    {
        return Cache::lock("orders:retry:{$order->id}", 30)->block(5, function () use ($order) {
            $order->refresh();
            $generation = $order->imageGenerations()->latest('id')->first();

            if (! $generation || $order->status !== OrderStatus::Failed) {
                throw new \LogicException('Only failed generations can be retried.');
            }

            $estimate = $this->estimateCost([
                'prompt' => $order->prompt,
                'size' => $order->size,
                'quality' => $order->quality,
                'reference_images' => $order->reference_images ?? [],
            ]);

            if ($generation->status === ImageGeneration::STATUS_SUBMITTING) {
                // A previous retry got no response: resend it with the same key, so it can't be created twice.
                $key = $generation->request_data['headers']['Idempotency-Key'];
            } else {
                if ($order->generation_id === null) {
                    throw new \LogicException('Only failed generations can be retried.');
                }

                $this->ensureAffordable($order->user, $estimate);

                $key = $order->generation_id; // the failed generation's id
                $failed = $generation->only(self::OUTCOME_COLUMNS);
                $generation->update([
                    'attempt' => $generation->attempt + 1,
                    'hashsum' => $generation->hashsum ?? $order->hashsum,
                    'status' => ImageGeneration::STATUS_SUBMITTING,
                    'generation_id' => null,
                    'image_url' => null,
                    'image_url_expires_at' => null,
                    'usage' => null,
                    'error_code' => null,
                    'error_message' => null,
                    'completed_at' => null,
                    'real_price' => null,
                    'user_price' => null,
                    'last_synced_at' => null,
                ]);
            }

            try {
                $remote = $this->sendToProvider($order, $generation, $key);
            } catch (PixelforgeException $e) {
                if (! $e->isAmbiguous() && isset($failed)) {
                    // Nothing was created: back to the failed attempt (the refused request/answer stay logged).
                    $generation->update($failed);
                }

                throw $e;
            }

            $estimate ??= $order->estimated_price;
            $generation->update(['estimated_price' => $estimate]);

            // Back to an unfinished order: clear the failed outcome; prices are set again when the retry finishes.
            $order->update([
                'status' => OrderStatus::Submitted,
                'attempts' => $generation->attempt,
                'estimated_price' => $estimate,
                'real_price' => null,
                'user_price' => null,
                'image_url' => null,
                'image_url_expires_at' => null,
                'usage' => null,
                'error_code' => null,
                'error_message' => null,
                'completed_at' => null,
            ]);
            $generation->applyRemote($remote); // stores generation_id, response_data, status ...

            return $order->refresh();
        });
    }

    /**
     * Send the generation request to Pixelforge, logging it on the order: request_data = what was sent
     * (headers + body), response_data = what came back (the generation object, or the error).
     *
     * @throws PixelforgeException
     */
    private function sendToProvider(Order $order, ImageGeneration $generation, string $idempotencyKey): Generation
    {
        $body = PixelforgeClient::generationBody(
            prompt: $generation->prompt,
            size: $generation->size,
            quality: $generation->quality,
            referenceImages: $generation->reference_images ?? [],
            // Pixelforge metadata: string keys → string values, returned on the generation and in every webhook.
            metadata: [
                'local_id' => (string) $generation->id,
                'user_id' => (string) $order->user_id,
                'order_id' => (string) $order->id,
                // Which attempt this generation belongs to: updates for an older attempt of the row are ignored.
                'attempt' => (string) $generation->attempt,
            ],
        );

        $request = ['headers' => ['Idempotency-Key' => $idempotencyKey], 'body' => $body];
        $order->update(['request_data' => $request]);
        $generation->update(['request_data' => $request]); // the attempt keeps its own copy

        try {
            return $this->client->createGeneration(
                prompt: $body['prompt'],
                size: $body['size'] ?? null,
                quality: $body['quality'] ?? null,
                referenceImages: $body['reference_images'] ?? [],
                metadata: $body['metadata'],
                idempotencyKey: $idempotencyKey,
            );
        } catch (PixelforgeException $e) {
            $error = [
                'http_status' => $e->httpStatus,
                'error' => array_filter([
                    'type' => $e->errorType,
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                    'param' => $e->param,
                    'errors' => $e->errors ?: null,
                ], fn ($value) => $value !== null),
            ];
            $order->update(['response_data' => $error]);
            if ($generation->exists) {
                $generation->update(['response_data' => $error]);
            }

            throw $e;
        }
    }

    /**
     * The user must be able to pay the generation's maximum price (estimate + markup) from their available
     * balance (balance minus what's reserved for their unfinished generations).
     *
     * @throws InsufficientBalanceException
     * @throws PriceUnavailableException when the price couldn't be estimated
     */
    private function ensureAffordable(User $user, ?int $estimate): void
    {
        if ($estimate === null) {
            throw new PriceUnavailableException('The generation price could not be estimated.');
        }

        $required = Money::withMarkup($estimate);
        $available = $user->availableBalance();

        if ($required > $available) {
            throw new InsufficientBalanceException($required, $available);
        }
    }

    /**
     * The most this request can cost (max text + reasoning tokens) at the current — just confirmed — pricing,
     * in micro-units (× 1,000,000, rounded up). Null if pricing can't be fetched; that doesn't block the generation.
     *
     * @param  array{prompt: string, size: string, quality: string, reference_images: list<string>}  $data
     */
    private function estimateCost(array $data): ?int
    {
        try {
            return Money::fromDecimal(CostCalculator::maxCost($this->pricing->pricing(), $data['prompt'], $data['size'], $data['quality'], count($data['reference_images'])));
        } catch (PixelforgeException $e) {
            Log::warning('Could not estimate the order cost', ['code' => $e->errorCode]);

            return null;
        }
    }

    /**
     * Handle a verified webhook event. Events arrive at least once and in any order.
     *
     * @param  array<string, mixed>  $event
     */
    public function handleWebhookEvent(array $event): void
    {
        $eventId = (string) ($event['id'] ?? '');
        $type = (string) ($event['type'] ?? '');

        if ($eventId === '' || ! str_starts_with($type, 'generation.') || ! is_array($event['data']['object'] ?? null)) {
            return; // ping or unknown event
        }

        DB::transaction(function () use ($eventId, $type, $event) {
            // Deduplicate by event id; rolled back if applying the event fails, so a retry can process it.
            // (Not relying on insertOrIgnore's affected-row count: SQLite can report stale counts.)
            if (DB::table('pixelforge_webhook_events')->where('id', $eventId)->exists()) {
                return;
            }

            try {
                DB::table('pixelforge_webhook_events')->insert([
                    'id' => $eventId,
                    'type' => $type,
                    'processed_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return; // the same event is being processed concurrently
            }

            $remote = Generation::fromArray($event['data']['object']);

            // The webhook can arrive before our POST /generations call returned, so also match by metadata.
            $generation = ImageGeneration::where('generation_id', $remote->id)->first()
                ?? (isset($remote->metadata['local_id']) ? ImageGeneration::find($remote->metadata['local_id']) : null);

            if (! $generation) {
                Log::warning('Pixelforge webhook for an unknown generation', ['event' => $eventId, 'generation' => $remote->id]);

                return;
            }

            $generation->applyRemote($remote);
        });
    }

    /**
     * Polling fallback (webhooks can be lost, and can't reach localhost): refresh the user's unfinished
     * generations from Pixelforge, at most once every few seconds each. Updates are copied onto their orders.
     */
    public function syncPending(User $user): void
    {
        $user->imageGenerations()
            ->pending()
            ->where(fn ($query) => $query->whereNull('last_synced_at')->orWhere('last_synced_at', '<=', now()->subSeconds(self::SYNC_INTERVAL)))
            ->get()
            ->each(function (ImageGeneration $generation) {
                try {
                    $generation->applyRemote($this->client->getGeneration($generation->generation_id));
                } catch (PixelforgeException $e) {
                    $generation->forceFill(['last_synced_at' => now()])->save();
                    Log::warning('Could not refresh Pixelforge generation', ['generation' => $generation->generation_id, 'error' => $e->errorCode]);
                }
            });
    }

    /**
     * The generation of an earlier submission with this idempotency key (same form), if any. If that earlier
     * attempt got no response and the user has since changed the request, it's a new request: a new key is used.
     *
     * @param  array{prompt: string, size: string, quality: string, reference_images: list<string>}  $content
     * @return array{0: ?ImageGeneration, 1: string} the generation (or null) and the key to use
     *
     * @throws \InvalidArgumentException when the key belongs to another user
     */
    private function findSubmission(User $user, array $content, string $idempotencyKey): array
    {
        $existing = ImageGeneration::where('idempotency_key', $idempotencyKey)->first();

        if (! $existing) {
            return [null, $idempotencyKey];
        }

        if ($existing->user_id !== $user->id) {
            throw new \InvalidArgumentException('Idempotency key belongs to another user.');
        }

        if (! $existing->generation_id && ! $this->sameRequest($existing, $content)) {
            return [null, (string) Str::uuid()];
        }

        return [$existing, $idempotencyKey];
    }

    /**
     * The generation row for a new order (attempt 1).
     *
     * @param  array{prompt: string, size: string, quality: string, reference_images: list<string>}  $content
     */
    private function createGeneration(User $user, Order $order, array $content, string $idempotencyKey): ImageGeneration
    {
        try {
            return $user->imageGenerations()->create([
                'order_id' => $order->id,
                'idempotency_key' => $idempotencyKey,
                'attempt' => 1,
                'hashsum' => $order->hashsum,
                'estimated_price' => $order->estimated_price,
                'status' => ImageGeneration::STATUS_SUBMITTING,
                'prompt' => $content['prompt'],
                'size' => $content['size'],
                'quality' => $content['quality'],
                'reference_images' => $content['reference_images'],
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request with the same key won the race: continue with its submission instead.
            $order->delete();
            $existing = ImageGeneration::where('idempotency_key', $idempotencyKey)->firstOrFail();

            if ($existing->user_id !== $user->id) {
                throw new \InvalidArgumentException('Idempotency key belongs to another user.');
            }

            return $existing;
        }
    }

    /**
     * @param  array{prompt: string, size: ImageSize, quality: ImageQuality, reference_images: list<string>}  $payload
     */
    private function sameRequest(ImageGeneration $generation, array $content): bool
    {
        return $generation->prompt === $content['prompt']
            && $generation->size === $content['size']
            && $generation->quality === $content['quality']
            && $generation->reference_images === $content['reference_images'];
    }
}
