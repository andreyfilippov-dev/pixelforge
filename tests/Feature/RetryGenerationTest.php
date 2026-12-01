<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\ImageGenerationManager;
use App\Services\Pixelforge\Data\Generation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class RetryGenerationTest extends TestCase
{
    use FakesPixelforge, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();
        $this->seedPricingCache();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->user = $this->fundedUser();
    }

    private function failedOrder(?User $user = null, string $providerId = 'gen_first'): Order
    {
        $user ??= $this->user;
        $order = $user->orders()->create([
            'status' => 'failed', 'request_data' => ['body' => ['prompt' => 'A fox [fail]', 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => []]], 'prompt' => 'A fox [fail]', 'size' => '1024x1024', 'quality' => 'medium',
            'reference_images' => [], 'generation_id' => $providerId, 'generation_status' => 'failed', 'estimated_price' => 1, 'real_price' => 0, 'user_price' => 0,
            'error_code' => 'internal_error', 'error_message' => 'Something went wrong on our side.', 'completed_at' => now(),
        ]);
        $user->imageGenerations()->create([
            'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid(), 'generation_id' => $providerId, 'status' => 'failed', 'attempt' => 1, 'real_price' => 0, 'user_price' => 0,
            'prompt' => 'A fox [fail]', 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => [],
        ]);

        return $order;
    }

    /** Metadata Pixelforge echoes back for the retried generation (attempt 2 of the order's row). */
    private function retryMetadata(Order $order, int $attempt = 2): array
    {
        return ['local_id' => (string) $order->imageGenerations()->sole()->id, 'user_id' => (string) $order->user_id, 'order_id' => (string) $order->id, 'attempt' => (string) $attempt];
    }

    private ?string $nextId = null;

    /** Pixelforge accepts the next create request and returns a generation with this id. */
    private function accepted(string $id = 'gen_retry'): void
    {
        $first = $this->nextId === null;
        $this->nextId = $id;

        if ($first) { // a single fake; later calls only change the id it returns. Echoes the metadata, like Pixelforge.
            Http::fake(['pixelforge.test/v1/generations' => fn (Request $request) => Http::response($this->generationPayload([
                'id' => $this->nextId, 'prompt' => 'A fox [fail]', 'size' => '1024x1024', 'quality' => 'medium',
                'metadata' => $request->data()['metadata'] ?? [],
            ]), 202)]);
        }
    }

    public function test_retrying_a_failed_generation_requests_a_new_one_for_the_same_order(): void
    {
        $order = $this->failedOrder();
        $this->accepted('gen_retry');

        $this->actingAs($this->user)
            ->postJson("/generations/{$order->id}/retry")
            ->assertStatus(202)
            ->assertJsonPath('data.order_id', $order->id)
            ->assertJsonPath('data.id', 'gen_retry')
            ->assertJsonPath('data.status', 'queued');

        // Key = the failed generation's id (order.generation_id), same order id in the metadata.
        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', 'gen_first')
            && $request->data()['metadata']['order_id'] === (string) $order->id
            && $request->data()['metadata']['attempt'] === '2'
            && $request->data()['prompt'] === 'A fox [fail]');

        $order->refresh();
        $this->assertSame(OrderStatus::Submitted, $order->status);
        $this->assertSame(2, $order->attempts);
        $this->assertSame('gen_retry', $order->generation_id);
        $this->assertSame('queued', $order->generation_status);
        $this->assertNull($order->real_price);
        $this->assertNull($order->user_price);
        $this->assertNull($order->error_message);
        $this->assertSame(69_020, $order->estimated_price); // Pixelforge's max at current pricing (the markup is added when shown)
        // The same row is reused: attempt 2, the new generation's id, its own request/response.
        $row = $order->imageGenerations()->sole();
        $this->assertSame(2, $row->attempt);
        $this->assertSame('gen_retry', $row->generation_id);
        $this->assertSame('queued', $row->status);
        $this->assertNull($row->real_price);
        $this->assertSame($order->hashsum, $row->hashsum);
        $this->assertSame(69_020, $row->estimated_price);
        $this->assertSame(['Idempotency-Key' => 'gen_first'], $row->request_data['headers']);
        $this->assertSame('gen_retry', $row->response_data['id']);

        // Logged on the order too: the request sent and Pixelforge's response.
        $this->assertSame(['Idempotency-Key' => 'gen_first'], $order->request_data['headers']);
        $this->assertSame((string) $order->id, $order->request_data['body']['metadata']['order_id']);
        $this->assertSame('gen_retry', $order->response_data['id']);
        $this->assertSame('queued', $order->response_data['status']);
    }

    public function test_the_list_shows_the_retried_row_as_unfinished(): void
    {
        $order = $this->failedOrder();
        $this->accepted();

        $this->actingAs($this->user)->postJson("/generations/{$order->id}/retry")->assertStatus(202);

        Http::fake(['pixelforge.test/v1/generations/gen_retry' => Http::response($this->generationPayload(['id' => 'gen_retry', 'status' => 'processing', 'metadata' => $this->retryMetadata($order)]))]);
        $this->travel(6)->seconds(); // past the refresh throttle
        $this->actingAs($this->user)->getJson('/generations')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_id', $order->id)
            ->assertJsonPath('data.0.status', 'processing')
            ->assertJsonPath('data.0.error', null)
            ->assertJsonPath('data.0.price', null);
    }

    public function test_a_retry_that_fails_again_can_be_retried_again(): void
    {
        $order = $this->failedOrder();
        $this->accepted('gen_retry');
        $this->actingAs($this->user)->postJson("/generations/{$order->id}/retry")->assertStatus(202);

        $order->imageGenerations()->sole()->applyRemote(Generation::fromArray($this->generationPayload([
            'id' => 'gen_retry', 'status' => 'failed', 'error' => ['code' => 'generation_failed', 'message' => 'Failed again.'], 'metadata' => $this->retryMetadata($order),
        ])));
        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
        $this->assertSame('Failed again.', $order->fresh()->error_message);

        $this->accepted('gen_third');
        $this->actingAs($this->user)->postJson("/generations/{$order->id}/retry")->assertStatus(202);

        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', 'gen_retry')); // the second failed generation
        $this->assertSame(3, $order->fresh()->attempts);
        $this->assertSame(1, $order->imageGenerations()->count());
        $this->assertSame([3, 'gen_third'], [$order->imageGenerations()->sole()->attempt, $order->imageGenerations()->sole()->generation_id]);
    }

    public function test_a_successful_retry_is_priced_and_the_old_generation_cannot_overwrite_it(): void
    {
        $order = $this->failedOrder();
        $this->accepted('gen_retry');
        $this->actingAs($this->user)->postJson("/generations/{$order->id}/retry")->assertStatus(202);

        $order->imageGenerations()->sole()->applyRemote(Generation::fromArray($this->succeededPayload(['id' => 'gen_retry', 'metadata' => $this->retryMetadata($order)])));
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(381_888, $order->fresh()->user_price);
        $this->assertSame(381_888, $order->imageGenerations()->sole()->user_price);

        // A late webhook for the first (failed) generation finds the same row via metadata, but it's attempt 1: ignored.
        app(ImageGenerationManager::class)->handleWebhookEvent([
            'id' => 'evt_late', 'type' => 'generation.failed',
            'data' => ['object' => $this->generationPayload(['id' => 'gen_first', 'status' => 'failed',
                'error' => ['code' => 'internal_error', 'message' => 'Old failure'],
                'metadata' => $this->retryMetadata($order, attempt: 1)])],
        ]);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame('gen_retry', $order->fresh()->generation_id);
        $this->assertSame('succeeded', $order->imageGenerations()->sole()->status);
    }

    public function test_a_refused_retry_keeps_the_order_failed(): void
    {
        $order = $this->failedOrder();
        Http::fake(['*' => Http::response($this->errorPayload('content_policy_violation', 'invalid_request_error'), 400)]);

        $this->actingAs($this->user)
            ->postJson("/generations/{$order->id}/retry")
            ->assertStatus(422)
            ->assertJsonPath('error.message', 'This prompt was rejected by the content policy. Please rephrase it.');

        $order->refresh();
        $this->assertSame(OrderStatus::Failed, $order->status);
        $this->assertSame(1, $order->attempts);
        $this->assertSame('gen_first', $order->generation_id);
        // The refused request and Pixelforge's answer are logged on the order.
        $this->assertSame('gen_first', $order->request_data['headers']['Idempotency-Key']);
        $this->assertSame(400, $order->response_data['http_status']);
        $this->assertSame('content_policy_violation', $order->response_data['error']['code']);
        $this->assertSame(1, $order->imageGenerations()->count());
    }

    public function test_a_busy_provider_returns_503_with_a_friendly_message(): void
    {
        $order = $this->failedOrder();
        Http::fake(['*' => Http::response($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '1'])]);

        $this->actingAs($this->user)
            ->postJson("/generations/{$order->id}/retry")
            ->assertStatus(503)
            ->assertJsonPath('error.message', 'The image generator is busy right now. Please try again in a few seconds.');

        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
    }

    public function test_a_retry_without_a_response_is_resent_with_the_same_key(): void
    {
        $order = $this->failedOrder();
        $timeout = true;
        Http::fake(function (Request $request) use (&$timeout) {
            return $timeout
                ? throw new ConnectionException('timed out')
                : Http::response($this->generationPayload(['id' => 'gen_retry', 'metadata' => $request->data()['metadata']]), 202, ['Idempotent-Replayed' => 'true']);
        });

        $this->actingAs($this->user)->postJson("/generations/{$order->id}/retry")->assertStatus(503);

        $timeout = false;
        $this->actingAs($this->user)->postJson("/generations/{$order->id}/retry")->assertStatus(202);

        $keys = collect(Http::recorded())->map(fn ($pair) => $pair[0]->header('Idempotency-Key')[0])->unique()->values()->all();
        $this->assertSame(['gen_first'], $keys);
        $this->assertSame(2, $order->fresh()->attempts);
        $this->assertSame(1, $order->imageGenerations()->count());
    }

    public function test_only_failed_orders_of_the_user_can_be_retried(): void
    {
        $completed = $this->failedOrder();
        $completed->update(['status' => 'completed', 'generation_status' => 'succeeded']);

        $this->actingAs($this->user)->postJson("/generations/{$completed->id}/retry")->assertStatus(409);

        $someoneElses = $this->failedOrder(User::factory()->create(), 'gen_other');
        $this->actingAs($this->user)->postJson("/generations/{$someoneElses->id}/retry")->assertNotFound();

        auth()->logout();
        $this->postJson("/generations/{$completed->id}/retry")->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_a_retry_needs_enough_balance(): void
    {
        $order = $this->failedOrder();
        $this->user->transactions()->delete(); // $0
        Http::fake();

        $this->actingAs($this->user)
            ->postJson("/generations/{$order->id}/retry")
            ->assertStatus(402)
            ->assertJsonPath('error.message', 'Not enough balance. Please top-up.');

        $this->assertSame(OrderStatus::Failed, $order->fresh()->status);
        $this->assertSame(1, $order->imageGenerations()->sole()->attempt);
        Http::assertNothingSent();
    }
}
