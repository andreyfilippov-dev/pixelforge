<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_belong_to_users_and_store_json_data(): void
    {
        $user = User::factory()->create();

        $order = $user->orders()->create([
            'status' => 'pending',
            'request_data' => ['items' => [['sku' => 'img-hd', 'qty' => 2]], 'note' => 'Ünïcode ok'],
        ]);

        $order = Order::findOrFail($order->id);
        $this->assertTrue($order->user->is($user));
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(['items' => [['sku' => 'img-hd', 'qty' => 2]], 'note' => 'Ünïcode ok'], $order->request_data);
        $this->assertCount(1, $user->orders);
    }

    public function test_user_id_must_reference_an_existing_user(): void
    {
        $this->expectException(QueryException::class);

        Order::forceCreate(['user_id' => 999, 'status' => 'pending', 'request_data' => []]);
    }

    public function test_a_user_with_orders_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $user->orders()->create(['status' => 'pending', 'request_data' => []]);

        $this->expectException(QueryException::class);

        $user->delete();
    }

    public function test_hashsum_is_the_xxh3_hash_of_the_request_content(): void
    {
        $content = ['prompt' => 'Ünïcode 🎨 https://example.com/a.png', 'size' => '1024x1024', 'quality' => 'high', 'reference_images' => []];
        $request = ['headers' => ['Idempotency-Key' => '7'], 'body' => $content + ['metadata' => ['order_id' => '7']]];

        $order = User::factory()->create()->orders()->create(['status' => 'pending', 'request_data' => $request]);

        // hashsum covers the request content only (not headers or metadata).
        $expected = hash('xxh3', json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertSame($expected, $order->hashsum);
        $this->assertSame(16, strlen($order->hashsum));

        // Still matches after a round trip through the database.
        $fresh = Order::findOrFail($order->id);
        $this->assertSame($request, $fresh->request_data);
        $this->assertSame(Order::hashData(Order::requestContent($fresh->request_data)), $fresh->hashsum);
        $this->assertTrue(Order::where('hashsum', $expected)->first()->is($order));
    }

    public function test_hashsum_follows_data_changes_and_cannot_be_set_directly(): void
    {
        $order = User::factory()->create()->orders()->create(['status' => 'pending', 'request_data' => ['body' => ['prompt' => 'a']], 'hashsum' => 'ffffffffffffffff']);
        $this->assertSame(Order::hashData(Order::requestContent(['body' => ['prompt' => 'a']])), $order->hashsum);

        $order->update(['request_data' => ['body' => ['prompt' => 'b']]]);
        $this->assertSame(Order::hashData(Order::requestContent(['body' => ['prompt' => 'b']])), $order->fresh()->hashsum);

        // Changing only headers/metadata keeps the hash.
        $before = $order->fresh()->hashsum;
        $order->update(['request_data' => ['headers' => ['Idempotency-Key' => '9'], 'body' => ['prompt' => 'b', 'metadata' => ['order_id' => '9']]]]);
        $this->assertSame($before, $order->fresh()->hashsum);
    }

    public function test_every_generation_belongs_to_an_order(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);

        $user->imageGenerations()->create([
            'idempotency_key' => 'no-order', 'status' => 'submitting',
            'prompt' => 'A', 'size' => '1024x1024', 'quality' => 'low', 'reference_images' => [],
        ]);
    }

    public function test_an_order_with_generations_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $order = $user->orders()->create(['status' => 'completed', 'request_data' => ['body' => ['prompt' => 'A']]]);
        $user->imageGenerations()->create([
            'order_id' => $order->id, 'idempotency_key' => 'k1', 'status' => 'succeeded',
            'prompt' => 'A', 'size' => '1024x1024', 'quality' => 'low', 'reference_images' => [],
        ]);

        $this->expectException(QueryException::class);

        $order->delete();
    }
}
