<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class GenerationHistoryTest extends TestCase
{
    use FakesPixelforge, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->user = User::factory()->create();
    }

    /** An order as stored after Pixelforge accepted it (and maybe finished it). */
    private function order(User $user, array $attributes = []): Order
    {
        return $user->orders()->create(array_replace([
            'status' => 'completed',
            'request_data' => ['prompt' => 'A fox'],
            'prompt' => 'A fox',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png'],
            'generation_id' => 'gen_'.Str::random(10),
            'generation_status' => 'succeeded',
            'image_url' => 'https://pixelforge.test/images/x.png?signature=1',
            'image_url_expires_at' => now()->addDay(),
            'usage' => ['total_tokens' => 10411],
            'estimated_price' => 373_875,
            'real_price' => 305_510,
            'user_price' => 381_888,
            'completed_at' => now(),
        ], $attributes));
    }

    public function test_lists_the_users_generations_from_the_orders_table(): void
    {
        $older = $this->order($this->user, ['generation_id' => 'gen_older', 'prompt' => 'Older']);
        $failed = $this->order($this->user, ['generation_id' => 'gen_failed', 'status' => 'failed', 'generation_status' => 'failed',
            'image_url' => null, 'usage' => null, 'real_price' => 0, 'user_price' => 0, 'error_message' => 'Could not draw it.']);
        $this->order($this->user, ['generation_id' => null, 'status' => 'rejected', 'generation_status' => null]); // never accepted
        $this->order(User::factory()->create(), ['generation_id' => 'gen_someone_else']);

        $this->actingAs($this->user)
            ->getJson('/generations')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 'gen_failed') // newest first
            ->assertJsonPath('data.0.order_id', $failed->id)
            ->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.error', 'Could not draw it.')
            ->assertJsonPath('data.0.price', 0)
            ->assertJsonPath('data.1.id', 'gen_older')
            ->assertJsonPath('data.1.status', 'succeeded')
            ->assertJsonPath('data.1.prompt', 'Older')
            ->assertJsonPath('data.1.size', '1536x1024')
            ->assertJsonPath('data.1.quality', 'high')
            ->assertJsonPath('data.1.reference_images', 1)
            ->assertJsonPath('data.1.image_url', 'https://pixelforge.test/images/x.png?signature=1')
            ->assertJsonPath('data.1.total_tokens', 10411)
            ->assertJsonPath('data.1.estimated_price', 467_344) // 373875 + 25%, rounded up
            ->assertJsonPath('data.1.price', 381_888)          // user_price
            ->assertJsonPath('next_cursor', null)
            ->assertJsonMissingPath('data.1.real_price');

        Http::assertNothingSent(); // nothing unfinished → no Pixelforge calls
    }

    public function test_status_filter_and_cursor_pagination(): void
    {
        foreach (range(1, 22) as $i) {
            $this->order($this->user, ['generation_id' => "gen_{$i}"]);
        }
        $this->order($this->user, ['generation_id' => 'gen_failed', 'status' => 'failed', 'generation_status' => 'failed', 'user_price' => 0]);

        $first = $this->actingAs($this->user)->getJson('/generations?status=succeeded')->assertOk()->assertJsonCount(20, 'data');
        $this->assertSame('gen_22', $first->json('data.0.id'));
        $this->assertNotNull($cursor = $first->json('next_cursor'));

        $this->actingAs($this->user)
            ->getJson("/generations?status=succeeded&cursor={$cursor}")
            ->assertJsonPath('data.*.id', ['gen_2', 'gen_1'])
            ->assertJsonPath('next_cursor', null);

        $this->actingAs($this->user)->getJson('/generations?status=failed')->assertJsonPath('data.*.id', ['gen_failed']);
    }

    public function test_expired_image_urls_are_not_returned(): void
    {
        $this->order($this->user, ['image_url_expires_at' => now()->subHour()]);

        $this->actingAs($this->user)
            ->getJson('/generations')
            ->assertJsonPath('data.0.image_url', null)
            ->assertJsonPath('data.0.image_expired', true);
    }

    public function test_unfinished_generations_are_refreshed_from_pixelforge_and_stored_on_the_order(): void
    {
        $order = $this->order($this->user, ['generation_id' => 'gen_running', 'status' => 'submitted', 'generation_status' => 'processing',
            'image_url' => null, 'image_url_expires_at' => null, 'usage' => null, 'real_price' => null, 'user_price' => null, 'completed_at' => null]);
        $this->user->imageGenerations()->create([
            'idempotency_key' => (string) Str::uuid(), 'generation_id' => 'gen_running', 'order_id' => $order->id, 'status' => 'processing',
            'prompt' => 'A fox', 'size' => '1536x1024', 'quality' => 'high', 'reference_images' => [],
        ]);

        Http::fake(['pixelforge.test/v1/generations/gen_running' => Http::response($this->succeededPayload(['id' => 'gen_running']))]);

        $this->actingAs($this->user)
            ->getJson('/generations')
            ->assertJsonPath('data.0.status', 'succeeded')
            ->assertJsonPath('data.0.image_url', fn ($url) => str_starts_with($url, 'https://pixelforge.test/images/'))
            ->assertJsonPath('data.0.total_tokens', 10411)
            ->assertJsonPath('data.0.price', 381_888);

        $order->refresh();
        $this->assertSame('succeeded', $order->generation_status);
        $this->assertSame('completed', $order->status->value);
        $this->assertSame(305_510, $order->real_price);
        Http::assertSentCount(1);

        // Finished now → not asked about again.
        $this->actingAs($this->user)->getJson('/generations');
        Http::assertSentCount(1);
    }

    public function test_refreshes_are_throttled_and_failures_dont_break_the_list(): void
    {
        $order = $this->order($this->user, ['generation_id' => 'gen_slow', 'status' => 'submitted', 'generation_status' => 'queued', 'user_price' => null]);
        $this->user->imageGenerations()->create([
            'idempotency_key' => (string) Str::uuid(), 'generation_id' => 'gen_slow', 'order_id' => $order->id, 'status' => 'queued',
            'prompt' => 'A fox', 'size' => '1536x1024', 'quality' => 'high', 'reference_images' => [],
        ]);

        Http::fake(['*' => Http::response($this->errorPayload('internal', 'api_error'), 500)]);

        $this->actingAs($this->user)->getJson('/generations')->assertOk()->assertJsonPath('data.0.status', 'queued');
        $this->actingAs($this->user)->getJson('/generations')->assertOk();
        Http::assertSentCount(1); // second request within 5 s: no new call

        $this->travel(6)->seconds();
        $this->actingAs($this->user)->getJson('/generations')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_status_and_cursor_are_validated_and_guests_are_rejected(): void
    {
        $this->actingAs($this->user)->getJson('/generations?status=deleted')->assertUnprocessable();
        $this->actingAs($this->user)->getJson('/generations?cursor=abc')->assertUnprocessable();

        auth()->logout();
        $this->getJson('/generations')->assertUnauthorized();
    }
}
