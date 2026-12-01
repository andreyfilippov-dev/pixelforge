<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UserBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_balance_column_is_gone(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'balance'));
    }

    public function test_new_users_have_a_zero_balance(): void
    {
        $this->assertSame(0, User::factory()->create()->balance);
    }

    public function test_balance_is_top_ups_minus_user_prices_in_micro_units(): void
    {
        $user = User::factory()->create();
        $user->transactions()->create(['amount' => 10_990_000]); // $10.99
        $user->transactions()->create(['amount' => 10_000]);     // $0.01
        $user->orders()->create(['status' => 'completed', 'request_data' => ['prompt' => 'a'], 'real_price' => 169_080, 'user_price' => 211_350]);
        $user->orders()->create(['status' => 'completed', 'request_data' => ['prompt' => 'b'], 'real_price' => 62_928, 'user_price' => 78_660]);
        $user->orders()->create(['status' => 'failed', 'request_data' => ['prompt' => 'c'], 'real_price' => 0, 'user_price' => 0]);              // not billed
        $user->orders()->create(['status' => 'submitted', 'request_data' => ['prompt' => 'd'], 'estimated_price' => 373_345]);                   // no price yet

        $other = User::factory()->create(); // someone else's money doesn't count
        $other->transactions()->create(['amount' => 5_000_000]);
        $other->orders()->create(['status' => 'completed', 'request_data' => ['prompt' => 'x'], 'real_price' => 999_999, 'user_price' => 1_249_999]);

        // Charged at user_price (with markup), not at Pixelforge's real_price.
        $this->assertSame(11_000_000 - 211_350 - 78_660, $user->fresh()->balance);
        $this->assertSame('10.709990', Money::toDecimal($user->fresh()->balance));
    }

    public function test_balance_cannot_be_set_through_registration(): void
    {
        $this->post('/register', [
            'name' => 'Eve',
            'email' => 'eve@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            'balance' => 1_000_000,
        ])->assertRedirect('/dashboard');

        $user = User::where('email', 'eve@example.com')->firstOrFail();
        $this->assertSame(0, $user->balance);
        $this->assertSame(0, $user->transactions()->count());
    }
}
