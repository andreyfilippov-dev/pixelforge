<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Data\Generation;
use App\Services\Pixelforge\Data\GenerationPage;
use App\Services\Pixelforge\Data\Pricing;
use BackedEnum;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Client for the Pixelforge image generation API.
 *
 * @see https://pixelforge.promptedit.dev/docs
 */
class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeout = 15,
        private readonly int $maxAttempts = 3,
        private readonly int $maxRetryDelay = 5,
    ) {}

    /**
     * POST /v1/generations — queue a new generation (returns it in the "queued" status).
     *
     * Always sent with an Idempotency-Key (generated when not given), so retries after 429/503/connection
     * errors can never create a second generation. Reuse the same key when retrying the same request later.
     *
     * @param  list<string>  $referenceImages  at most 4 http(s) URLs
     * @param  array<string, string>  $metadata  at most 20 keys, values up to 500 chars
     *
     * @throws PixelforgeException
     */
    public function createGeneration(
        string $prompt,
        string|BackedEnum|null $size = null,
        string|BackedEnum|null $quality = null,
        array $referenceImages = [],
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): Generation {
        $response = $this->send('POST', 'generations', [
            'json' => self::generationBody($prompt, $size, $quality, $referenceImages, $metadata),
            'headers' => ['Idempotency-Key' => $idempotencyKey ?? (string) Str::uuid()],
        ]);

        return Generation::fromArray(
            $response->json(),
            replayed: strtolower((string) $response->header('Idempotent-Replayed')) === 'true',
        );
    }

    /**
     * The JSON body createGeneration() sends (optional fields left out), e.g. to log it.
     *
     * @param  list<string>  $referenceImages
     * @param  array<string, string>  $metadata
     * @return array<string, mixed>
     */
    public static function generationBody(
        string $prompt,
        string|BackedEnum|null $size = null,
        string|BackedEnum|null $quality = null,
        array $referenceImages = [],
        array $metadata = [],
    ): array {
        return array_filter([
            'prompt' => $prompt,
            'size' => $size instanceof BackedEnum ? $size->value : $size,
            'quality' => $quality instanceof BackedEnum ? $quality->value : $quality,
            'reference_images' => array_values($referenceImages) ?: null,
            'metadata' => $metadata ? array_map('strval', $metadata) : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * GET /v1/generations/{id}
     *
     * @throws PixelforgeException
     */
    public function getGeneration(string $id): Generation
    {
        return Generation::fromArray($this->send('GET', 'generations/'.rawurlencode($id))->json());
    }

    /**
     * GET /v1/generations — newest first, cursor paginated.
     *
     * @throws PixelforgeException
     */
    public function listGenerations(int $limit = 20, string|GenerationStatus|null $status = null, ?string $cursor = null): GenerationPage
    {
        $query = array_filter([
            'limit' => $limit,
            'status' => $status instanceof GenerationStatus ? $status->value : $status,
            'cursor' => $cursor,
        ], fn ($value) => $value !== null);

        return GenerationPage::fromArray($this->send('GET', 'generations', ['query' => $query])->json());
    }

    /**
     * GET /v1/pricing — current rates and token rules (no authentication needed).
     *
     * @throws PixelforgeException
     */
    public function getPricing(): Pricing
    {
        return Pricing::fromArray($this->send('GET', 'pricing', [], authenticated: false)->json());
    }

    /**
     * GET /v1/usage — what Pixelforge billed for this API key, per UTC day (dates are YYYY-MM-DD, at most 92 days).
     *
     * @return array{object: string, start_date: string, end_date: string, data: list<array<string, mixed>>, total: array<string, mixed>}
     *
     * @throws PixelforgeException
     */
    public function getUsage(?string $startDate = null, ?string $endDate = null): array
    {
        $query = array_filter(['start_date' => $startDate, 'end_date' => $endDate]);

        return $this->send('GET', 'usage', ['query' => $query])->json();
    }

    /**
     * Send a request, retrying rate-limit/overload/connection failures with backoff.
     * Honors Retry-After, caps the number of attempts and never waits longer than $maxRetryDelay.
     *
     * @param  array{json?: array<string, mixed>, query?: array<string, mixed>, headers?: array<string, string>}  $options
     *
     * @throws PixelforgeException
     */
    private function send(string $method, string $path, array $options = [], bool $authenticated = true): Response
    {
        if ($authenticated && blank($this->apiKey)) {
            throw PixelforgeException::missingApiKey();
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->request($authenticated)
                    ->withHeaders($options['headers'] ?? [])
                    ->send($method, $path, array_filter([
                        'json' => $options['json'] ?? null,
                        'query' => $options['query'] ?? null,
                    ], fn ($value) => $value !== null));
            } catch (ConnectionException $e) {
                $exception = PixelforgeException::connectionFailed($e);
                $this->waitBeforeRetry($exception, $attempt);

                continue;
            }

            if ($response->successful()) {
                return $response;
            }

            $this->waitBeforeRetry(PixelforgeException::fromResponse($response), $attempt);
        }
    }

    /**
     * @throws PixelforgeException when the failure isn't retryable or retries are exhausted
     */
    private function waitBeforeRetry(PixelforgeException $exception, int $attempt): void
    {
        if (! $exception->isRetryable() || $attempt >= $this->maxAttempts) {
            throw $exception;
        }

        // Respect Retry-After; otherwise back off exponentially (1s, 2s, 4s, ...).
        $delay = $exception->retryAfter ?? 2 ** ($attempt - 1);

        if ($delay > $this->maxRetryDelay) {
            throw $exception;
        }

        Sleep::for($delay)->seconds();
    }

    private function request(bool $authenticated): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->withUserAgent('pixelforge-laravel')
            ->connectTimeout(5)
            ->timeout($this->timeout)
            ->when($authenticated, fn (PendingRequest $request) => $request->withToken((string) $this->apiKey));
    }
}
