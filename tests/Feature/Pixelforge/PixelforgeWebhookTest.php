<?php

namespace Tests\Feature\Pixelforge;

use App\Enums\OrderStatus;
use App\Models\ImageGeneration;
use App\Models\Order;
use App\Models\User;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class PixelforgeWebhookTest extends TestCase
{
    use FakesPixelforge, RefreshDatabase;

    private ImageGeneration $generation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();

        // Every generation belongs to an order.
        $user = User::factory()->create();
        $order = $user->orders()->create(['status' => 'submitted', 'request_data' => ['body' => ['prompt' => 'A lighthouse']], 'estimated_price' => 373_875]);
        $this->generation = $user->imageGenerations()->create([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'generation_id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
            'status' => 'queued',
            'prompt' => 'A lighthouse',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => [],
        ]);
    }

    /** The generation's order (created in setUp). */
    private function linkOrder(): Order
    {
        return $this->generation->order;
    }

    private function deliver(string $type, array $object, string $eventId = 'evt_1', ?string $signature = null): TestResponse
    {
        $payload = json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'created_at' => '2026-11-04T14:03:29Z',
            'data' => ['object' => $object],
        ]);

        return $this->call('POST', '/webhooks/pixelforge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => $signature ?? WebhookSignature::sign($payload, self::WEBHOOK_SECRET),
            'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => '1',
            'HTTP_USER_AGENT' => 'Pixelforge-Webhooks/1.0',
            'HTTP_PIXELFORGE_EVENT_ID' => $eventId,
            'HTTP_PIXELFORGE_EVENT_TYPE' => $type,
        ], $payload);
    }

    public function test_succeeded_event_updates_the_generation(): void
    {
        $order = $this->linkOrder();

        $this->deliver('generation.succeeded', $this->succeededPayload())->assertNoContent();

        $generation = $this->generation->fresh();
        $this->assertSame('succeeded', $generation->status);
        $this->assertNotNull($generation->image_url);
        $this->assertSame(10411, $generation->usage['total_tokens']);
        // Real price from the webhook's usage × rates: $0.305510 → 305510 micro-units.
        $this->assertSame(305_510, $order->fresh()->real_price);
        $this->assertSame(381_888, $order->fresh()->user_price); // charged to the user: + 25%
        $this->assertSame([305_510, 381_888], [$this->generation->fresh()->real_price, $this->generation->fresh()->user_price]); // the attempt too
        $this->assertSame('succeeded', $this->generation->fresh()->response_data['status']);

        // The generation's data is stored on the order too (the list is served from orders).
        $order->refresh();
        $this->assertSame('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', $order->generation_id);
        $this->assertSame('succeeded', $order->response_data['status']); // the webhook's generation object, as received
        $this->assertSame(10411, $order->response_data['usage']['total_tokens']);
        $this->assertSame('succeeded', $order->generation_status);
        $this->assertNotNull($order->image_url);
        $this->assertSame(10411, $order->usage['total_tokens']);
        $this->assertSame('40.00', $order->rates['output_tokens']);
        $this->assertNotNull($order->completed_at);
    }

    public function test_failed_event_records_the_error(): void
    {
        $order = $this->linkOrder();

        $this->deliver('generation.failed', $this->generationPayload([
            'status' => 'failed',
            'error' => ['code' => 'generation_failed', 'message' => 'The model could not produce an image for this prompt.'],
        ]))->assertNoContent();

        $generation = $this->generation->fresh();
        $this->assertSame('failed', $generation->status);
        $this->assertSame('generation_failed', $generation->error_code);
        $this->assertSame(0, $order->fresh()->real_price); // failed generations aren't billed
        $this->assertSame(0, $order->fresh()->user_price);
        $this->assertSame('failed', $order->fresh()->generation_status);
        $this->assertSame('The model could not produce an image for this prompt.', $order->fresh()->error_message);
    }

    public function test_duplicate_events_are_processed_once(): void
    {
        $this->deliver('generation.processing', $this->generationPayload(['status' => 'processing']), 'evt_1')->assertNoContent();
        ImageGeneration::whereKey($this->generation->id)->update(['status' => 'queued']); // reset, to detect reprocessing

        $this->deliver('generation.processing', $this->generationPayload(['status' => 'processing']), 'evt_1')->assertNoContent();

        $this->assertSame('queued', $this->generation->fresh()->status);
        $this->assertDatabaseCount('pixelforge_webhook_events', 1);
    }

    public function test_out_of_order_events_never_move_a_generation_backwards(): void
    {
        $this->deliver('generation.succeeded', $this->succeededPayload(), 'evt_2')->assertNoContent();
        $this->deliver('generation.processing', $this->generationPayload(['status' => 'processing']), 'evt_1')->assertNoContent();

        $this->assertSame('succeeded', $this->generation->fresh()->status);
    }

    public function test_event_arriving_before_the_create_call_returned_is_matched_by_metadata(): void
    {
        $this->generation->forceFill(['generation_id' => null, 'status' => 'submitting'])->save();

        $this->deliver('generation.processing', $this->generationPayload([
            'status' => 'processing',
            'metadata' => ['local_id' => (string) $this->generation->id],
        ]))->assertNoContent();

        $generation = $this->generation->fresh();
        $this->assertSame('processing', $generation->status);
        $this->assertSame('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', $generation->generation_id);
    }

    public function test_invalid_or_stale_signatures_are_rejected(): void
    {
        $this->deliver('generation.succeeded', $this->succeededPayload(), signature: 't=123,v1=bad')->assertStatus(400);
        $this->deliver('generation.succeeded', $this->succeededPayload(), signature: WebhookSignature::sign('{}', 'whsec_other'))->assertStatus(400);

        $stale = json_encode(['id' => 'evt_1']);
        $this->call('POST', '/webhooks/pixelforge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => WebhookSignature::sign($stale, self::WEBHOOK_SECRET, time() - 600),
        ], $stale)->assertStatus(400);

        $this->assertSame('queued', $this->generation->fresh()->status);
        $this->assertDatabaseCount('pixelforge_webhook_events', 0);
    }

    public function test_ping_and_unknown_generations_are_acknowledged(): void
    {
        $payload = json_encode(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'created_at' => '2026-11-04T14:03:29Z', 'data' => []]);
        $this->call('POST', '/webhooks/pixelforge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => WebhookSignature::sign($payload, self::WEBHOOK_SECRET),
        ], $payload)->assertNoContent();

        $this->deliver('generation.succeeded', $this->succeededPayload(['id' => 'gen_unknown']), 'evt_9')->assertNoContent();

        $this->assertSame('queued', $this->generation->fresh()->status);
    }

    public function test_webhooks_do_not_start_sessions_or_set_cookies(): void
    {
        $response = $this->deliver('generation.processing', $this->generationPayload(['status' => 'processing']));

        $response->assertNoContent();
        $this->assertEmpty($response->headers->getCookies());
        $this->assertDatabaseCount('sessions', 0);
    }

    public function test_webhooks_are_not_redirected_or_blocked_by_csrf(): void
    {
        // Pixelforge doesn't follow redirects and has no CSRF token: a signed POST must be answered directly.
        $this->deliver('generation.processing', $this->generationPayload(['status' => 'processing']))
            ->assertStatus(204)
            ->assertHeaderMissing('Location');
    }

    public function test_final_events_update_the_linked_order(): void
    {
        $order = $this->generation->user->orders()->create(['status' => 'submitted', 'request_data' => ['prompt' => 'A lighthouse']]);
        $this->generation->order()->associate($order)->save();

        $this->deliver('generation.succeeded', $this->succeededPayload())->assertNoContent();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_user_price_uses_the_configured_markup(): void
    {
        config(['app.markup_percent' => 40]);
        $order = $this->linkOrder();

        $this->deliver('generation.succeeded', $this->succeededPayload())->assertNoContent();

        $this->assertSame(427_714, $order->fresh()->user_price); // 305510 × 1.40
        $this->assertSame(11_000_000 - 427_714, tap($this->generation->user, fn ($u) => $u->transactions()->create(['amount' => 11_000_000]))->fresh()->balance);
    }
}
