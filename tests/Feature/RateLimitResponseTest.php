<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\FakesPixelforge;
use Tests\TestCase;

class RateLimitResponseTest extends TestCase
{
    use FakesPixelforge, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePixelforge();
        Http::preventStrayRequests();
    }

    public function test_rate_limited_generate_goes_back_with_a_form_error_instead_of_the_429_page(): void
    {
        $user = $this->fundedUser();
        foreach (range(1, 20) as $_) { // invalid submits still count towards the limit
            $this->actingAs($user)->withHeaders(['X-Inertia' => 'true'])->post('/generate', []);
        }

        $this->actingAs($user)
            ->from('/generate')
            ->withHeaders(['X-Inertia' => 'true'])
            ->post('/generate', ['prompt' => 'A fox', 'size' => '1024x1024', 'quality' => 'medium', 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect('/generate')
            ->assertHeader('Retry-After')
            ->assertSessionHasErrors('throttle');

        $this->assertMatchesRegularExpression('/^Too many requests\. Please wait \d+ seconds? and try again\.$/', session('errors')->first('throttle'));

        Http::assertNothingSent();
    }

    public function test_rate_limited_json_requests_get_a_json_error(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 30) as $_) {
            $this->actingAs($user)->getJson('/generations')->assertOk();
        }

        $this->actingAs($user)
            ->getJson('/generations')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'too_many_requests')
            ->assertJsonPath('error.message', fn ($message) => str_starts_with($message, 'Too many requests. Please wait'));
    }

    public function test_requests_within_the_limit_are_unaffected(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/generations')->assertOk();
    }

    public function test_each_endpoint_has_its_own_counter(): void
    {
        $user = User::factory()->create();

        // Using up the list's limit (as the table's polling would) doesn't block generating or price checks.
        foreach (range(1, 30) as $_) {
            $this->actingAs($user)->getJson('/generations');
        }
        $this->actingAs($user)->getJson('/generations')->assertStatus(429);

        $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true'])
            ->post('/generate', [])
            ->assertSessionDoesntHaveErrors('throttle'); // gets validation errors instead, i.e. it wasn't rate limited
    }
}
