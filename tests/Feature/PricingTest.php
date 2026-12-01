<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class PricingTest extends TestCase
{
    use FakesPixelforge, RefreshDatabase;

    /** The payload documented at https://pixelforge.promptedit.dev/docs#pricing-and-token-usage */
    private const DOCUMENTED = [
        'object' => 'pricing',
        'currency' => 'usd',
        'unit' => 'per_1m_tokens',
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'tokens' => [
            'characters_per_text_token' => 4,
            'text_token_variance' => 0.15,
            'per_reference_image' => 765,
            'output' => [
                'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
            ],
            'reasoning' => [
                'low' => ['min' => 0, 'max' => 500],
                'medium' => ['min' => 200, 'max' => 2000],
                'high' => ['min' => 1000, 'max' => 8000],
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_returns_the_pixelforge_pricing_payload(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(self::DOCUMENTED)]);

        $this->actingAs(User::factory()->create())
            ->getJson('/pricing')
            ->assertOk()
            ->assertExactJson(self::DOCUMENTED);
    }

    public function test_pricing_is_cached_in_the_local_file_store(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(self::DOCUMENTED)]);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/pricing')->assertOk();
        $this->actingAs($user)->getJson('/pricing')->assertOk();

        Http::assertSentCount(1);

        $this->assertSame('file', config('cache.stores.pixelforge.driver'));
        $this->assertSame(self::DOCUMENTED, Cache::store('pixelforge')->get(PricingCache::KEY));
        $this->assertNotEmpty(File::allFiles(config('cache.stores.pixelforge.path')));
    }

    public function test_cached_pricing_expires_after_the_ttl(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(self::DOCUMENTED)]);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/pricing')->assertOk();
        $this->travel(config('services.pixelforge.pricing_ttl') + 1)->seconds();
        $this->actingAs($user)->getJson('/pricing')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_generate_page_loads_pricing_right_after_rendering(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(self::DOCUMENTED)]);

        $this->actingAs(User::factory()->create())
            ->get('/generate')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Generate')
                ->missing('pricing') // not part of the initial render...
                ->loadDeferredProps(fn (Assert $reload) => $reload // ...fetched by the follow-up request
                    ->where('pricing', self::DOCUMENTED)));

        Http::assertSentCount(1);
    }

    public function test_generate_page_gets_null_pricing_when_pixelforge_is_down(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->errorPayload('internal', 'api_error'), 500)]);

        $this->actingAs(User::factory()->create())
            ->get('/generate')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload->where('pricing', null)));
    }

    public function test_unknown_fields_from_the_provider_are_not_passed_through(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(self::DOCUMENTED + ['internal' => 'secret'])]);

        $this->actingAs(User::factory()->create())
            ->getJson('/pricing')
            ->assertOk()
            ->assertJsonMissingPath('internal');
    }

    public function test_provider_errors_return_503_and_are_not_cached(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::sequence()
            ->push($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])
            ->push($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])
            ->push($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])
            ->push(self::DOCUMENTED)]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/pricing')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '2')
            ->assertJsonPath('error.code', 'pricing_unavailable');

        $this->actingAs($user)->getJson('/pricing')->assertOk()->assertJsonPath('rates.output_tokens', '40.00');
    }

    public function test_guests_cannot_see_pricing(): void
    {
        $this->getJson('/pricing')->assertUnauthorized();
        $this->get('/pricing')->assertRedirect('/login');
    }
}
