<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class PricingCheckTest extends TestCase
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

    private function pricing(string $outputRate = '40.00', int $highSquareOutput = 4300): array
    {
        return [
            'object' => 'pricing',
            'currency' => 'usd',
            'unit' => 'per_1m_tokens',
            'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => $outputRate, 'reasoning_tokens' => '12.50'],
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => ['high' => ['1024x1024' => $highSquareOutput]],
                'reasoning' => ['high' => ['min' => 1000, 'max' => 8000]],
            ],
        ];
    }

    private function cached(): mixed
    {
        return Cache::store('pixelforge')->get(PricingCache::KEY);
    }

    public function test_unchanged_price_lets_the_generation_proceed(): void
    {
        Cache::store('pixelforge')->put(PricingCache::KEY, $this->pricing(), 600);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check', ['pricing' => $this->pricing()])
            ->assertOk()
            ->assertJsonPath('changed', false)
            ->assertJsonPath('pricing.rates.output_tokens', '40.00');

        Http::assertSentCount(1); // always re-reads the API, even with a warm cache
    }

    public function test_changed_price_is_reported_and_replaces_the_cache(): void
    {
        Cache::store('pixelforge')->put(PricingCache::KEY, $this->pricing(), 600);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing(outputRate: '45.00'))]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check', ['pricing' => $this->pricing()])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('pricing.rates.output_tokens', '45.00')
            ->assertJsonPath('previous.rates.output_tokens', '40.00');

        $this->assertSame('45.00', $this->cached()['rates']['output_tokens']);
    }

    public function test_token_rule_changes_count_as_a_price_change(): void
    {
        Cache::store('pixelforge')->put(PricingCache::KEY, $this->pricing(), 600);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing(highSquareOutput: 5000))]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check')
            ->assertJsonPath('changed', true)
            ->assertJsonPath('previous.tokens.output.high.1024x1024', 4300);

        $this->assertSame(5000, $this->cached()['tokens']['output']['high']['1024x1024']);
    }

    public function test_page_showing_older_pricing_than_the_cache_is_warned(): void
    {
        // Someone else already refreshed the cache; this page still shows the old price.
        Cache::store('pixelforge')->put(PricingCache::KEY, $this->pricing(outputRate: '45.00'), 600);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing(outputRate: '45.00'))]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check', ['pricing' => $this->pricing()])
            ->assertJsonPath('changed', true)
            ->assertJsonPath('previous.rates.output_tokens', '40.00');
    }

    public function test_empty_cache_is_filled_without_a_warning(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check')
            ->assertJsonPath('changed', false)
            ->assertJsonPath('previous', null);

        $this->assertSame($this->pricing(), $this->cached());
    }

    public function test_numerically_equal_values_are_not_a_change(): void
    {
        $cached = $this->pricing();
        $cached['rates']['reasoning_tokens'] = '12.5';
        $cached['tokens'] = array_reverse($cached['tokens'], true); // key order doesn't matter
        Cache::store('pixelforge')->put(PricingCache::KEY, $cached, 600);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check', ['pricing' => $cached])
            ->assertJsonPath('changed', false);
    }

    public function test_provider_errors_return_503_and_keep_the_cache(): void
    {
        Cache::store('pixelforge')->put(PricingCache::KEY, $this->pricing(), 600);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->errorPayload('overloaded', 'api_error'), 503, ['Retry-After' => '2'])]);

        $this->actingAs($this->user)
            ->postJson('/pricing/check', ['pricing' => $this->pricing()])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'pricing_unavailable');

        $this->assertSame($this->pricing(), $this->cached());
    }

    public function test_guests_cannot_check_prices(): void
    {
        $this->postJson('/pricing/check')->assertUnauthorized();
        Http::assertNothingSent();
    }
}
