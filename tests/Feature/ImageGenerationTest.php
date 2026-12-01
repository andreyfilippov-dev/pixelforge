<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\ImageGeneration;
use App\Models\Order;
use App\Models\User;
use App\Services\ImageGenerationManager;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\Data\Generation;
use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class ImageGenerationTest extends TestCase
{
    use FakesPixelforge, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();
        $this->seedPricingCache();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function validInput(array $overrides = []): array
    {
        return array_merge([
            'prompt' => 'A pixel-art castle at sunset',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => ['', '', '', ''],
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/generate')->assertRedirect('/login');
        $this->post('/generate', $this->validInput())->assertRedirect('/login');
    }

    public function test_page_renders_with_options_defaults_and_a_fresh_idempotency_key(): void
    {
        $this->actingAs($this->fundedUser())
            ->get('/generate')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Generate')
                ->where('sizes', fn ($sizes) => collect($sizes)->pluck('value')->all() === ['1024x1024', '1536x1024', '1024x1536'])
                ->where('qualities', fn ($qualities) => collect($qualities)->pluck('value')->all() === ['low', 'medium', 'high'])
                ->where('defaults', ['size' => '1024x1024', 'quality' => 'medium'])
                ->where('limits', ['promptMaxLength' => 4000, 'maxReferenceImages' => 4])
                ->where('idempotencyKey', fn (string $key) => Str::isUuid($key)));
    }

    public function test_submitting_starts_a_generation_at_pixelforge(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload([
            'id' => 'gen_abc', 'prompt' => 'A dragon made of circuits', 'size' => '1536x1024', 'quality' => 'high',
            'reference_images' => ['https://example.com/a.png', 'http://example.com/b.jpg'],
        ]), 202)]);

        $user = $this->fundedUser();
        $key = (string) Str::uuid();

        $this->actingAs($user)
            ->from('/generate')
            ->post('/generate', $this->validInput([
                'prompt' => "  A dragon made of circuits  \n",
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/a.png', '', 'http://example.com/b.jpg', ''],
                'idempotency_key' => $key,
            ]))
            ->assertRedirect('/generate')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $generation = ImageGeneration::sole();

        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', (string) Order::sole()->id)
            && $request->data() === [
                'prompt' => 'A dragon made of circuits',
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/a.png', 'http://example.com/b.jpg'],
                'metadata' => ['local_id' => (string) $generation->id, 'user_id' => (string) $user->id, 'order_id' => (string) Order::sole()->id, 'attempt' => '1'],
            ]);

        $this->assertSame($user->id, $generation->user_id);
        $this->assertSame('gen_abc', $generation->generation_id);
        $this->assertSame('queued', $generation->status);
        $this->assertSame($key, $generation->idempotency_key);
    }

    public function test_resubmitting_the_same_form_does_not_start_a_second_generation(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();
        $input = $this->validInput();

        $this->actingAs($user)->post('/generate', $input)->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/generate', $input)->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        $this->assertSame(1, ImageGeneration::count());
    }

    public function test_content_policy_rejection_is_shown_on_the_prompt(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('content_policy_violation', 'invalid_request_error'), 400)]);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput(['prompt' => 'something [blocked]']))
            ->assertSessionHasErrors('prompt')
            ->assertSessionMissing('generate.retry_idempotency_key');

        $this->assertSame(0, ImageGeneration::count());
    }

    public function test_provider_overload_after_retries_shows_a_friendly_error(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])]);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput())
            ->assertSessionHasErrors(['generation' => 'The image generator is busy right now. Please try again in a few seconds.']);

        Http::assertSentCount(3);
        $this->assertSame(0, ImageGeneration::count());
    }

    public function test_provider_validation_errors_are_mapped_to_fields(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('validation_failed', 'invalid_request_error', 'Invalid.', [
            'param' => 'reference_images.0',
            'errors' => ['reference_images.0' => ['The reference image must be a valid URL.']],
        ]), 422)]);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput(['reference_images' => ['https://example.com/a.png']]))
            ->assertSessionHasErrors(['reference_images.0' => 'The reference image must be a valid URL.']);
    }

    public function test_missing_api_key_shows_a_generic_error(): void
    {
        config(['services.pixelforge.api_key' => null]);
        $this->app->forgetInstance(PixelforgeClient::class);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput())
            ->assertSessionHasErrors(['generation' => 'Image generation is unavailable right now. Please try again later.']);
    }

    public function test_a_timeout_keeps_the_key_so_the_retry_replays_instead_of_duplicating(): void
    {
        $user = $this->fundedUser();
        $key = (string) Str::uuid();
        $timeout = true;

        Http::fake(function () use (&$timeout) {
            return $timeout
                ? throw new ConnectionException('timed out')
                : Http::response($this->generationPayload(['id' => 'gen_replayed']), 202, ['Idempotent-Replayed' => 'true']);
        });

        $this->actingAs($user)
            ->post('/generate', $this->validInput(['idempotency_key' => $key]))
            ->assertSessionHasErrors('generation')
            ->assertSessionHas('generate.retry_idempotency_key', $key);

        $this->assertSame('submitting', ImageGeneration::sole()->status);

        // The form is re-rendered with the same key...
        $this->actingAs($user)->get('/generate')
            ->assertInertia(fn (Assert $page) => $page->where('idempotencyKey', $key));

        // ...and the retry is sent with it (Pixelforge replays the generation if it was created after all).
        $timeout = false;

        $this->actingAs($user)
            ->post('/generate', $this->validInput(['idempotency_key' => $key]))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('generate.retry_idempotency_key');

        // The retry reuses the order, so it's sent with the same Idempotency-Key (the order id).
        $sentKeys = collect(Http::recorded())->map(fn ($pair) => $pair[0]->header('Idempotency-Key')[0])->unique()->values()->all();
        $this->assertSame([(string) Order::sole()->id], $sentKeys);
        $this->assertSame('gen_replayed', ImageGeneration::sole()->generation_id);
    }

    public function test_changing_the_request_after_a_timeout_uses_a_new_key(): void
    {
        $user = $this->fundedUser();
        $key = (string) Str::uuid();
        $timeout = true;

        Http::fake(function () use (&$timeout) {
            return $timeout
                ? throw new ConnectionException('timed out')
                : Http::response($this->generationPayload(['id' => 'gen_new']), 202);
        });

        $this->actingAs($user)->post('/generate', $this->validInput(['idempotency_key' => $key]));

        $timeout = false;
        $this->actingAs($user)
            ->post('/generate', $this->validInput(['idempotency_key' => $key, 'prompt' => 'Something else']))
            ->assertSessionHasNoErrors();

        $newOrder = Order::where('prompt', 'Something else')->sole();
        Http::assertSent(fn (Request $request) => $request->data()['prompt'] === 'Something else'
            && $request->hasHeader('Idempotency-Key', (string) $newOrder->id));
        $this->assertSame(2, ImageGeneration::count());
        $this->assertSame('Something else', ImageGeneration::where('generation_id', 'gen_new')->value('prompt'));
    }

    public function test_another_users_idempotency_key_is_rejected(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);
        $input = $this->validInput();

        $this->actingAs($this->fundedUser())->post('/generate', $input);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $input)
            ->assertSessionHasErrors('generation');

        Http::assertSentCount(1);
    }

    public function test_prompt_is_required_and_limited_to_4000_characters(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => '']))
            ->assertSessionHasErrors('prompt');

        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => str_repeat('a', 4001)]))
            ->assertSessionHasErrors('prompt');

        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => str_repeat('a', 4000)]))
            ->assertSessionHasNoErrors();
    }

    public function test_size_quality_and_idempotency_key_are_validated(): void
    {
        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput(['size' => '512x512', 'quality' => 'ultra', 'idempotency_key' => 'nope']))
            ->assertSessionHasErrors(['size', 'quality', 'idempotency_key']);

        Http::assertNothingSent();
    }

    public function test_reference_images_must_be_urls_and_at_most_four(): void
    {
        $user = $this->fundedUser();

        $this->actingAs($user)
            ->post('/generate', $this->validInput(['reference_images' => ['not-a-url', 'ftp://example.com/x.png', '', '']]))
            ->assertSessionHasErrors(['reference_images.0', 'reference_images.1'])
            ->assertSessionDoesntHaveErrors(['reference_images.2', 'reference_images.3']);

        $this->actingAs($user)
            ->post('/generate', $this->validInput(['reference_images' => array_fill(0, 5, 'https://example.com/a.png')]))
            ->assertSessionHasErrors('reference_images');

        Http::assertNothingSent();
    }

    public function test_an_order_is_recorded_before_calling_pixelforge(): void
    {
        $user = $this->fundedUser();
        $key = (string) Str::uuid();
        $orderWhenCalled = null;

        Http::fake(function () use (&$orderWhenCalled) {
            $orderWhenCalled = Order::sole()->only('status', 'request_data', 'hashsum');

            return Http::response($this->generationPayload(['id' => 'gen_ordered']), 202);
        });

        $this->actingAs($user)
            ->post('/generate', $this->validInput([
                'prompt' => '  A red fox  ',
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/a.png', '', '', ''],
                'idempotency_key' => $key,
            ]))
            ->assertSessionHasNoErrors();

        $expectedData = [
            'prompt' => 'A red fox',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png'],
        ];

        // At the moment Pixelforge was called, the order already existed...
        $this->assertSame(OrderStatus::Pending, $orderWhenCalled['status']);
        // request_data = the request being sent: headers + body (content + metadata).
        $order = Order::sole();
        $this->assertSame(['Idempotency-Key' => (string) $order->id], $orderWhenCalled['request_data']['headers']);
        $this->assertSame($expectedData + ['metadata' => [
            'local_id' => (string) ImageGeneration::sole()->id, 'user_id' => (string) $user->id, 'order_id' => (string) $order->id, 'attempt' => '1',
        ]], $orderWhenCalled['request_data']['body']);
        // hashsum covers only the request content (not headers/metadata), so identical requests match.
        $this->assertSame(hash('xxh3', json_encode($expectedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $orderWhenCalled['hashsum']);

        // ...and it's marked submitted once Pixelforge accepted the request; its response is logged.
        $order->refresh();
        $this->assertSame('gen_ordered', $order->response_data['id']);
        $this->assertSame('queued', $order->response_data['status']);

        // The attempt's row has the same columns as the order.
        $generation = ImageGeneration::sole();
        $this->assertSame(1, $generation->attempt);
        $this->assertSame('gen_ordered', $generation->generation_id);
        $this->assertSame($order->hashsum, $generation->hashsum);
        $this->assertSame($order->estimated_price, $generation->estimated_price);
        $this->assertSame($order->request_data, $generation->request_data);
        $this->assertSame($order->response_data, $generation->response_data);
        $this->assertNull($generation->real_price); // not finished yet
        $this->assertSame(OrderStatus::Submitted, $order->status);
        $this->assertTrue($order->user->is($user));
        $this->assertTrue(ImageGeneration::sole()->order->is($order));
        $this->assertSame(['A red fox', '1536x1024', 'high', ['https://example.com/a.png']], [$order->prompt, $order->size, $order->quality, $order->reference_images]);
        $this->assertSame('gen_ordered', $order->generation_id);
        $this->assertSame('queued', $order->generation_status);
    }

    public function test_rejected_requests_mark_the_order_rejected(): void
    {
        Http::fake(['*' => Http::response($this->errorPayload('content_policy_violation', 'invalid_request_error'), 400)]);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput(['prompt' => 'something [blocked]']))
            ->assertSessionHasErrors('prompt');

        $this->assertSame(OrderStatus::Rejected, Order::sole()->status);
    }

    public function test_resubmitting_the_same_form_creates_one_order(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();
        $input = $this->validInput();

        $this->actingAs($user)->post('/generate', $input);
        $this->actingAs($user)->post('/generate', $input);

        $this->assertSame(1, Order::count());
    }

    public function test_a_retry_after_a_timeout_reuses_the_pending_order(): void
    {
        $user = $this->fundedUser();
        $input = $this->validInput();
        $timeout = true;

        Http::fake(function () use (&$timeout) {
            return $timeout
                ? throw new ConnectionException('timed out')
                : Http::response($this->generationPayload(['id' => 'gen_retry']), 202);
        });

        $this->actingAs($user)->post('/generate', $input)->assertSessionHasErrors('generation');
        $this->assertSame(OrderStatus::Pending, Order::sole()->status);

        $timeout = false;
        $this->actingAs($user)->post('/generate', $input)->assertSessionHasNoErrors();

        $this->assertSame(OrderStatus::Submitted, Order::sole()->status);

        // Both attempts carried the same order_id, so Pixelforge's idempotency check sees identical parameters.
        $orderIds = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data()['metadata']['order_id'] ?? null)->unique()->values()->all();
        $this->assertSame([(string) Order::sole()->id], $orderIds);
    }

    public function test_changing_the_request_after_a_timeout_records_a_new_order(): void
    {
        $user = $this->fundedUser();
        $key = (string) Str::uuid();
        $timeout = true;

        Http::fake(function () use (&$timeout) {
            return $timeout
                ? throw new ConnectionException('timed out')
                : Http::response($this->generationPayload(['id' => 'gen_other']), 202);
        });

        $this->actingAs($user)->post('/generate', $this->validInput(['idempotency_key' => $key]));
        $timeout = false;
        $this->actingAs($user)->post('/generate', $this->validInput(['idempotency_key' => $key, 'prompt' => 'Something else']));

        $this->assertSame(2, Order::count());
        $this->assertSame(OrderStatus::Pending, Order::where('prompt', 'A pixel-art castle at sunset')->sole()->status);
        $this->assertSame(OrderStatus::Submitted, Order::where('prompt', 'Something else')->sole()->status);
    }

    public function test_validation_failures_create_no_order(): void
    {
        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput(['prompt' => '']))
            ->assertSessionHasErrors('prompt');

        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    public function test_the_same_request_is_not_sent_twice(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        // A fresh form (new idempotency key) with exactly the same content.
        $this->actingAs($user)
            ->post('/generate', $this->validInput(['prompt' => '  A pixel-art castle at sunset ']))
            ->assertSessionHasErrors(['duplicate' => "You've already sent a request with exactly these settings. Change the prompt or settings to generate another image."])
            ->assertSessionMissing('generate.retry_idempotency_key');

        Http::assertSentCount(1);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, ImageGeneration::count());
    }

    public function test_changing_any_setting_makes_it_a_new_request(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput());
        $this->actingAs($user)->post('/generate', $this->validInput(['quality' => 'high']))->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/generate', $this->validInput(['reference_images' => ['https://example.com/a.png']]))->assertSessionHasNoErrors();

        $this->assertSame(3, Order::count());
        Http::assertSentCount(3);
    }

    public function test_a_rejected_request_can_be_sent_again(): void
    {
        $user = $this->fundedUser();
        $busy = true;

        Http::fake(function () use (&$busy) {
            return $busy
                ? Http::response($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '1'])
                : Http::response($this->generationPayload(), 202);
        });

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasErrors('generation');
        $this->assertSame(OrderStatus::Rejected, Order::sole()->status);

        $busy = false;
        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        $this->assertSame([OrderStatus::Rejected, OrderStatus::Submitted], Order::orderBy('id')->get()->pluck('status')->all());
    }

    public function test_a_failed_generation_can_be_requested_again(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(['id' => 'gen_will_fail']), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        ImageGeneration::sole()->applyRemote(Generation::fromArray($this->generationPayload([
            'id' => 'gen_will_fail', 'status' => 'failed', 'error' => ['code' => 'internal_error', 'message' => 'Please retry.'],
        ])));
        $this->assertSame(OrderStatus::Failed, Order::sole()->status);

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        $this->assertSame(2, Order::count());
    }

    public function test_completed_orders_still_block_the_same_request(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(['id' => 'gen_done']), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput());
        ImageGeneration::sole()->applyRemote(Generation::fromArray($this->succeededPayload(['id' => 'gen_done'])));
        $this->assertSame(OrderStatus::Completed, Order::sole()->status);

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasErrors('duplicate');
        $this->assertSame(1, Order::count());
    }

    public function test_other_users_can_send_the_same_request(): void
    {
        Http::fake(['*' => Http::response($this->generationPayload(), 202)]);

        $this->actingAs($this->fundedUser())->post('/generate', $this->validInput())->assertSessionHasNoErrors();
        $this->actingAs($this->fundedUser())->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        $this->assertSame(2, Order::count());
    }

    public function test_the_order_stores_the_estimated_max_cost(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput(['quality' => 'high', 'size' => '1536x1024', 'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png']]))
            ->assertSessionHasNoErrors();

        $expected = CostCalculator::maxCost(
            Pricing::fromArray($this->pricingPayload()),
            'A pixel-art castle at sunset', '1536x1024', 'high', 2,
        );
        $this->assertSame('0.373345000', $expected); // 9×5 + 1530×10 + 6450×40 + 8000×12.5 = 373345 per 1M tokens
        $this->assertSame(373_345, Order::sole()->estimated_price); // micro-units
    }

    public function test_unavailable_pricing_blocks_the_generation(): void
    {
        // Without a price the balance can't be checked, so nothing is created or sent.
        Cache::store('pixelforge')->flush();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->errorPayload('internal', 'api_error'), 500)]);

        $this->actingAs($this->fundedUser())
            ->post('/generate', $this->validInput())
            ->assertSessionHasErrors(['generation' => "We couldn't check the price right now. Please try again in a moment."]);

        $this->assertSame(0, Order::count());
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/v1/generations'));
    }

    public function test_idempotency_key_is_the_order_id_and_matches_the_metadata(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => 'Another one']))->assertSessionHasNoErrors();

        $sent = collect(Http::recorded())->map(fn ($pair) => [$pair[0]->header('Idempotency-Key')[0], $pair[0]->data()['metadata']['order_id']]);
        $this->assertSame(Order::orderBy('id')->pluck('id')->map(fn ($id) => [(string) $id, (string) $id])->all(), $sent->all());
    }

    public function test_idempotency_key_prefix_can_be_configured(): void
    {
        config(['services.pixelforge.idempotency_prefix' => 'prod-']);
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);

        $this->actingAs($this->fundedUser())->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', 'prod-'.Order::sole()->id)
            && $request->data()['metadata']['order_id'] === (string) Order::sole()->id);
    }

    // Defaults (28-char prompt, 1024x1024, medium, no references): max $0.069045 + 25% = $0.08630625 → 86307 micro-units.

    public function test_not_enough_balance_is_refused_before_anything_is_created(): void
    {
        Http::fake();
        $user = $this->fundedUser(50_000); // $0.05

        $this->actingAs($user)
            ->post('/generate', $this->validInput())
            ->assertSessionHasErrors(['balance' => 'Not enough balance. Please top-up.'])
            ->assertSessionMissing('generate.retry_idempotency_key');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, ImageGeneration::count());
        Http::assertNothingSent();
    }

    public function test_exactly_enough_balance_is_accepted(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);

        $this->actingAs($this->fundedUser(86_307))->post('/generate', $this->validInput())->assertSessionHasNoErrors();

        $this->assertSame(1, Order::count());
    }

    public function test_running_generations_reserve_their_maximum_price(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser(100_000); // $0.10: enough for one

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();
        $this->assertSame(100_000 - 86_307, $user->availableBalance()); // the first one's maximum is reserved

        $this->actingAs($user)
            ->post('/generate', $this->validInput(['prompt' => 'Something different']))
            ->assertSessionHasErrors('balance');

        $this->assertSame(1, Order::count());
    }

    public function test_the_reservation_is_replaced_by_the_real_price_when_the_generation_finishes(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(['id' => 'gen_done']), 202)]);
        $user = $this->fundedUser(200_000); // $0.20

        $this->actingAs($user)->post('/generate', $this->validInput())->assertSessionHasNoErrors();
        ImageGeneration::sole()->applyRemote(Generation::fromArray($this->succeededPayload(['id' => 'gen_done'])));

        // Charged the real user price ($0.381888 here) instead of the reservation → now overdrawn, nothing reserved.
        $this->assertSame(200_000 - 381_888, $user->availableBalance());
        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => 'Next one']))->assertSessionHasErrors('balance');

        $user->transactions()->create(['amount' => 1_000_000]); // top up $1
        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => 'Next one']))->assertSessionHasNoErrors();
    }

    public function test_test_keyword_prompts_may_be_sent_repeatedly(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();

        foreach (['[succeed]', '[succeed]', '  [SUCCEED] ', '[fail]', '[fail]', '[slow]', '[slow]', '[duplicate]', '[duplicate]'] as $prompt) {
            $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => $prompt]))->assertSessionHasNoErrors();
        }

        $this->assertSame(9, Order::count());
        Http::assertSentCount(9);
    }

    public function test_prompts_that_only_contain_a_keyword_are_still_checked_for_duplicates(): void
    {
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->generationPayload(), 202)]);
        $user = $this->fundedUser();

        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => 'A cat [fail]']))->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/generate', $this->validInput(['prompt' => 'A cat [fail]']))->assertSessionHasErrors('duplicate');

        $this->assertSame(1, Order::count());
    }

    public function test_keyword_detection(): void
    {
        foreach (['[blocked]', '[overloaded]', '[fail]', '[succeed]', '[slow]', '[duplicate]', ' [Fail] ', '[SLOW]'] as $prompt) {
            $this->assertTrue(ImageGenerationManager::allowsDuplicates($prompt), $prompt);
        }
        foreach (['fail', '[fail] now', 'A [slow] fox', '[unknown]', ''] as $prompt) {
            $this->assertFalse(ImageGenerationManager::allowsDuplicates($prompt), $prompt);
        }
    }
}
