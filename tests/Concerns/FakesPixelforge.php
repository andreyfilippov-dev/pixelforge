<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Support\Facades\Cache;

trait FakesPixelforge
{
    protected const PIXELFORGE_URL = 'https://pixelforge.test/v1';

    protected const WEBHOOK_SECRET = 'whsec_test';

    protected function configurePixelforge(): void
    {
        config([
            'services.pixelforge.base_url' => self::PIXELFORGE_URL,
            'services.pixelforge.api_key' => 'pf_test_key',
            'services.pixelforge.webhook_secret' => self::WEBHOOK_SECRET,
            'services.pixelforge.max_attempts' => 3,
            'services.pixelforge.max_retry_delay' => 5,
        ]);

        $this->app->forgetInstance(PixelforgeClient::class);

        // Use a test-only directory for the pixelforge file cache, so tests never touch the dev cache.
        config(['cache.stores.pixelforge.path' => storage_path('framework/testing/cache/pixelforge')]);
        config(['cache.stores.pixelforge.lock_path' => storage_path('framework/testing/cache/pixelforge')]);
        Cache::forgetDriver('pixelforge');
        Cache::store('pixelforge')->flush();
    }

    /**
     * A generation object as documented, with overrides.
     *
     * @return array<string, mixed>
     */
    protected function generationPayload(array $overrides = []): array
    {
        return array_replace([
            'id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
            'object' => 'generation',
            'status' => 'queued',
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'metadata' => ['order_id' => '1042'],
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => [
                'input_text_tokens' => '5.00',
                'input_image_tokens' => '10.00',
                'output_tokens' => '40.00',
                'reasoning_tokens' => '12.50',
            ],
            'error' => null,
            'created_at' => '2026-11-04T14:03:11Z',
            'started_at' => null,
            'completed_at' => null,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    protected function succeededPayload(array $overrides = []): array
    {
        return $this->generationPayload(array_replace([
            'status' => 'succeeded',
            'image_url' => 'https://pixelforge.test/images/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K.png?expires=1&signature=x',
            'image_url_expires_at' => now()->addDay()->toIso8601ZuluString(),
            'usage' => [
                'input_text_tokens' => 12,
                'input_image_tokens' => 765,
                'output_tokens' => 6450,
                'reasoning_tokens' => 3184,
                'total_tokens' => 10411,
            ],
            'started_at' => '2026-11-04T14:03:13Z',
            'completed_at' => '2026-11-04T14:03:29Z',
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    protected function errorPayload(string $code, string $type, string $message = 'Error.', array $extra = []): array
    {
        return ['error' => array_merge(['type' => $type, 'code' => $code, 'message' => $message], $extra)];
    }

    /**
     * GET /v1/pricing as documented.
     *
     * @return array<string, mixed>
     */
    protected function pricingPayload(): array
    {
        return [
            'object' => 'pricing',
            'currency' => 'usd',
            'unit' => 'per_1m_tokens',
            'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                    'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                    'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
                ],
                'reasoning' => ['low' => ['min' => 0, 'max' => 500], 'medium' => ['min' => 200, 'max' => 2000], 'high' => ['min' => 1000, 'max' => 8000]],
            ],
        ];
    }

    /** Put the documented pricing in the file cache (as if the page had just loaded it). */
    protected function seedPricingCache(): void
    {
        Cache::store('pixelforge')->put(PricingCache::KEY, $this->pricingPayload(), 600);
    }

    /** A user with money to spend (micro-units; default $100). */
    protected function fundedUser(int $micros = 100_000_000): User
    {
        $user = User::factory()->create();
        if ($micros > 0) {
            $user->transactions()->create(['amount' => $micros]);
        }

        return $user;
    }
}
