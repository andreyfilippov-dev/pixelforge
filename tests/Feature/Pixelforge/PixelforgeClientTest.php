<?php

namespace Tests\Feature\Pixelforge;

use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use App\Services\Pixelforge\GenerationStatus;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class PixelforgeClientTest extends TestCase
{
    use FakesPixelforge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function client(): PixelforgeClient
    {
        return app(PixelforgeClient::class);
    }

    public function test_create_generation_sends_the_documented_request(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);

        $generation = $this->client()->createGeneration(
            prompt: 'A lighthouse on a cliff at dawn, oil painting',
            size: ImageSize::Landscape,
            quality: ImageQuality::High,
            referenceImages: ['https://example.com/style.png'],
            metadata: ['order_id' => 1042],
            idempotencyKey: 'key-1',
        );

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::PIXELFORGE_URL.'/generations'
            && $request->hasHeader('Authorization', 'Bearer pf_test_key')
            && $request->hasHeader('Idempotency-Key', 'key-1')
            && $request->data() === [
                'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/style.png'],
                'metadata' => ['order_id' => '1042'],
            ]);

        $this->assertSame('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', $generation->id);
        $this->assertSame(GenerationStatus::Queued, $generation->status);
        $this->assertSame('12.50', $generation->rates['reasoning_tokens']);
        $this->assertFalse($generation->replayed);
    }

    public function test_optional_parameters_are_omitted_and_a_key_is_always_sent(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);

        $this->client()->createGeneration('A cat');

        Http::assertSent(fn (Request $request) => $request->data() === ['prompt' => 'A cat']
            && $request->hasHeader('Idempotency-Key')
            && strlen($request->header('Idempotency-Key')[0]) === 36);
    }

    public function test_replayed_responses_are_flagged(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(['status' => 'processing']), 202, ['Idempotent-Replayed' => 'true'])]);

        $generation = $this->client()->createGeneration('A cat', idempotencyKey: 'key-1');

        $this->assertTrue($generation->replayed);
        $this->assertSame(GenerationStatus::Processing, $generation->status);
    }

    public function test_overloaded_is_retried_with_the_same_idempotency_key(): void
    {
        Http::fakeSequence()
            ->push($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])
            ->push($this->generationPayload(), 202);

        $generation = $this->client()->createGeneration('A cat', idempotencyKey: 'key-1');

        $this->assertSame(GenerationStatus::Queued, $generation->status);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', 'key-1'));
        Sleep::assertSequence([Sleep::for(2)->seconds()]);
    }

    public function test_retries_are_capped(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])]);

        try {
            $this->client()->createGeneration('A cat');
            $this->fail('Expected an exception');
        } catch (PixelforgeException $e) {
            $this->assertSame(PixelforgeException::OVERLOADED, $e->errorCode);
            $this->assertSame(503, $e->httpStatus);
        }

        Http::assertSentCount(3);
        Sleep::assertSleptTimes(2);
    }

    public function test_long_retry_after_is_not_waited_for(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('rate_limit_exceeded', 'rate_limit_error'), 429, ['Retry-After' => '30'])]);

        try {
            $this->client()->getGeneration('gen_1');
            $this->fail('Expected an exception');
        } catch (PixelforgeException $e) {
            $this->assertSame(PixelforgeException::RATE_LIMIT_EXCEEDED, $e->errorCode);
            $this->assertSame(30, $e->retryAfter);
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_non_retryable_errors_are_thrown_immediately_with_details(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('validation_failed', 'invalid_request_error', 'The selected size is invalid.', [
            'param' => 'size',
            'errors' => ['size' => ['The size must be one of: 1024x1024, 1536x1024, 1024x1536.']],
        ]), 422)]);

        try {
            $this->client()->createGeneration('A cat', size: '512x512');
            $this->fail('Expected an exception');
        } catch (PixelforgeException $e) {
            $this->assertSame(PixelforgeException::VALIDATION_FAILED, $e->errorCode);
            $this->assertSame('invalid_request_error', $e->errorType);
            $this->assertSame('size', $e->param);
            $this->assertSame(['size' => ['The size must be one of: 1024x1024, 1536x1024, 1024x1536.']], $e->errors);
            $this->assertFalse($e->isRetryable());
        }

        Http::assertSentCount(1);
    }

    public function test_daily_limit_is_not_retried(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('daily_limit_exceeded', 'rate_limit_error'), 429)]);

        try {
            $this->client()->createGeneration('A cat');
            $this->fail('Expected an exception');
        } catch (PixelforgeException $e) {
            $this->assertSame(PixelforgeException::DAILY_LIMIT_EXCEEDED, $e->errorCode);
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_connection_failures_are_retried_and_reported_as_ambiguous(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        try {
            $this->client()->createGeneration('A cat', idempotencyKey: 'key-1');
            $this->fail('Expected an exception');
        } catch (PixelforgeException $e) {
            $this->assertTrue($e->isAmbiguous());
            $this->assertSame(PixelforgeException::CONNECTION_FAILED, $e->errorCode);
        }

        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
    }

    public function test_missing_api_key_fails_without_a_request(): void
    {
        config(['services.pixelforge.api_key' => null]);
        $this->app->forgetInstance(PixelforgeClient::class);
        Http::fake();

        try {
            $this->client()->getGeneration('gen_1');
            $this->fail('Expected an exception');
        } catch (PixelforgeException $e) {
            $this->assertSame(PixelforgeException::INVALID_API_KEY, $e->errorCode);
        }

        Http::assertNothingSent();
    }

    public function test_get_generation_parses_a_succeeded_generation(): void
    {
        Http::fake(['pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K' => Http::response($this->succeededPayload())]);

        $generation = $this->client()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(10411, $generation->usage->totalTokens);
        $this->assertNotNull($generation->imageUrl);
        $this->assertSame('2026-11-04T14:03:29+00:00', $generation->completedAt->toIso8601String());
    }

    public function test_failed_generation_exposes_its_error(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload([
            'status' => 'failed',
            'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side while generating.'],
        ]))]);

        $generation = $this->client()->getGeneration('gen_1');

        $this->assertSame('internal_error', $generation->errorCode);
        $this->assertTrue($generation->status->isFinal());
    }

    public function test_list_generations_paginates(): void
    {
        Http::fake(['pixelforge.test/v1/generations*' => Http::response([
            'object' => 'list',
            'data' => [$this->succeededPayload()],
            'has_more' => true,
            'next_cursor' => 'cursor-2',
        ])]);

        $page = $this->client()->listGenerations(limit: 2, status: GenerationStatus::Succeeded, cursor: 'cursor-1');

        Http::assertSent(fn (Request $request) => $request->url() === self::PIXELFORGE_URL.'/generations?limit=2&status=succeeded&cursor=cursor-1');
        $this->assertCount(1, $page->data);
        $this->assertTrue($page->hasMore);
        $this->assertSame('cursor-2', $page->nextCursor);
    }

    public function test_pricing_needs_no_authentication(): void
    {
        config(['services.pixelforge.api_key' => null]);
        $this->app->forgetInstance(PixelforgeClient::class);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response([
            'object' => 'pricing',
            'currency' => 'usd',
            'unit' => 'per_1m_tokens',
            'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
            'tokens' => ['per_reference_image' => 765],
        ])]);

        $pricing = $this->client()->getPricing();

        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization'));
        $this->assertSame('40.00', $pricing->rates['output_tokens']);
        $this->assertSame(765, $pricing->tokens['per_reference_image']);
    }

    public function test_usage_report(): void
    {
        Http::fake(['pixelforge.test/v1/usage*' => Http::response(['object' => 'usage', 'start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'data' => [], 'total' => ['cost_usd' => '0.169080000']])]);

        $usage = $this->client()->getUsage('2026-11-01', '2026-11-02');

        Http::assertSent(fn (Request $request) => $request->url() === self::PIXELFORGE_URL.'/usage?start_date=2026-11-01&end_date=2026-11-02');
        $this->assertSame('0.169080000', $usage['total']['cost_usd']);
    }
}
