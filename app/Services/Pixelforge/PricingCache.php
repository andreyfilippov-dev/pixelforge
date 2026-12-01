<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Data\Pricing;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;

/**
 * Pixelforge pricing (GET /v1/pricing), cached in the "pixelforge" file cache store.
 *
 * Rates can change, so they're read from the API rather than hardcoded, but at most once per TTL.
 */
class PricingCache
{
    public const KEY = 'pixelforge.pricing';

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly CacheFactory $cache,
    ) {}

    /**
     * The documented pricing payload. Fetched from the API on a cache miss; failures are not cached.
     *
     * @return array{object: string, currency: string, unit: string, rates: array<string, string>, tokens: array<string, mixed>}
     *
     * @throws PixelforgeException
     */
    public function get(): array
    {
        return $this->store()->remember(
            self::KEY,
            (int) config('services.pixelforge.pricing_ttl', 600),
            fn () => $this->client->getPricing()->toArray(),
        );
    }

    /**
     * @throws PixelforgeException
     */
    public function pricing(): Pricing
    {
        return Pricing::fromArray($this->get());
    }

    /**
     * Fetch the current pricing from the API (bypassing the cache) and compare it with the cached value.
     * If it differs — or nothing was cached — the cache is replaced with the fresh pricing.
     *
     * @return array{pricing: array<string, mixed>, previous: ?array<string, mixed>, changed: bool}
     *
     * @throws PixelforgeException
     */
    public function refresh(): array
    {
        $previous = $this->store()->get(self::KEY);
        $fresh = $this->client->getPricing()->toArray();
        $changed = is_array($previous) && ! self::same($fresh, $previous);

        if ($changed || ! is_array($previous)) {
            $this->store()->put(self::KEY, $fresh, (int) config('services.pixelforge.pricing_ttl', 600));
        }

        return ['pricing' => $fresh, 'previous' => is_array($previous) ? $previous : null, 'changed' => $changed];
    }

    /**
     * Same prices and token rules? Key order doesn't matter and numeric values compare by value ("12.5" == "12.50").
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function same(array $a, array $b): bool
    {
        return $a == $b;
    }

    public function forget(): void
    {
        $this->store()->forget(self::KEY);
    }

    private function store(): Repository
    {
        return $this->cache->store(config('services.pixelforge.cache_store', 'pixelforge'));
    }
}
