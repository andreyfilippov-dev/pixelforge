<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BalanceTopUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_top_up(): void
    {
        $this->post('/balance/top-up', ['amount' => '10'])->assertRedirect('/login');
    }

    public function test_balance_and_currency_are_shared_with_every_page(): void
    {
        $user = User::factory()->create();
        $user->transactions()->create(['amount' => 12_340_000]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.balance', 12_340_000)
                ->where('app.currency', 'USD')
                ->where('app.markupPercent', 25));
    }

    #[DataProvider('validAmounts')]
    public function test_valid_amounts_are_added_in_micro_units(string|int|float $amount, int $expectedMicros): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/generate')
            ->post('/balance/top-up', ['amount' => $amount])
            ->assertRedirect('/generate')
            ->assertSessionHasNoErrors();

        $this->assertSame($expectedMicros, $user->fresh()->balance);
        $this->assertSame([$expectedMicros], $user->transactions()->pluck('amount')->all());
    }

    public static function validAmounts(): array
    {
        return [
            'decimal' => ['10.99', 10_990_000],
            'one decimal digit' => ['10.9', 10_900_000],
            'whole number' => ['25', 25_000_000],
            'comma separator' => ['5,50', 5_500_000],
            'whitespace' => ['  7.05 ', 7_050_000],
            'minimum' => ['0.01', 10_000],
            'maximum' => ['10000', 10_000_000_000],
            'json number' => [3.3, 3_300_000],
        ];
    }

    public function test_top_ups_accumulate(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/balance/top-up', ['amount' => '10.99']);
        $this->actingAs($user)->post('/balance/top-up', ['amount' => '0.01']);

        $this->assertSame(11_000_000, $user->fresh()->balance);
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amounts_are_rejected(mixed $amount): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/balance/top-up', ['amount' => $amount])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, $user->fresh()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public static function invalidAmounts(): array
    {
        return [
            'empty' => [''],
            'zero' => ['0'],
            'zero decimals' => ['0.00'],
            'negative' => ['-5'],
            'text' => ['abc'],
            'three decimals' => ['10.999'],
            'over maximum' => ['10000.01'],
            'thousands separator' => ['1,000.00'],
            'exponent' => ['1e3'],
            'array' => [['10']],
        ];
    }

    public function test_each_top_up_is_recorded_as_a_transaction(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 30));
        $user = User::factory()->create();

        $this->actingAs($user)->post('/balance/top-up', ['amount' => '10.99']);
        $this->travel(5)->minutes();
        $this->actingAs($user)->post('/balance/top-up', ['amount' => '0.01']);

        $transactions = $user->transactions()->orderBy('id')->get();
        $this->assertSame([10_990_000, 10_000], $transactions->pluck('amount')->all());
        $this->assertSame(['2026-12-01 10:30:00', '2026-12-01 10:35:00'], $transactions->map(fn ($t) => $t->topped_up_at->format('Y-m-d H:i:s'))->all());

        // The balance always equals the sum of the user's top-ups.
        $this->assertSame((int) $user->transactions()->sum('amount'), $user->fresh()->balance);
    }

    public function test_a_failed_transaction_insert_leaves_the_balance_unchanged(): void
    {
        $user = User::factory()->create();
        Transaction::creating(fn () => throw new \RuntimeException('database hiccup'));

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($user)->post('/balance/top-up', ['amount' => '5']);
            $this->fail('Expected an exception');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $user->fresh()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public function test_a_user_with_transactions_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $user->transactions()->create(['amount' => 500]);

        $this->expectException(QueryException::class);

        $user->delete();
    }
}
