<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.report_password' => 'secret-report']);
    }

    private function unlock(): void
    {
        $this->post('/report/unlock', ['password' => 'secret-report'])->assertRedirect('/report');
    }

    private function order(User $user, string $completedAt, ?int $userPrice, ?int $realPrice, string $status = 'completed'): Order
    {
        return $user->orders()->create([
            'status' => $status, 'request_data' => ['body' => ['prompt' => "p{$completedAt}{$userPrice}"]],
            'prompt' => 'A fox', 'size' => '1024x1024', 'quality' => 'medium',
            'user_price' => $userPrice, 'real_price' => $realPrice,
            'completed_at' => $userPrice === null ? null : $completedAt,
        ]);
    }

    public function test_the_report_is_disabled_without_a_password(): void
    {
        config(['app.report_password' => '']);

        $this->get('/report')->assertNotFound();
        $this->post('/report/unlock', ['password' => ''])->assertNotFound();
    }

    public function test_the_report_asks_for_the_password_first(): void
    {
        $this->get('/report')->assertOk()->assertInertia(fn (Assert $page) => $page->component('ReportLogin')->missing('totals'));
    }

    public function test_a_wrong_password_is_rejected(): void
    {
        $this->from('/report')->post('/report/unlock', ['password' => 'nope'])->assertRedirect('/report')->assertSessionHasErrors(['password' => 'Wrong password.']);

        $this->get('/report')->assertInertia(fn (Assert $page) => $page->component('ReportLogin'));
    }

    public function test_password_attempts_are_rate_limited(): void
    {
        foreach (range(1, 5) as $_) {
            $this->post('/report/unlock', ['password' => 'nope']);
        }

        $this->withHeaders(['X-Inertia' => 'true'])->from('/report')
            ->post('/report/unlock', ['password' => 'secret-report'])
            ->assertSessionHasErrors('throttle');
    }

    public function test_totals_and_the_per_day_and_user_summary(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $this->order($ada, '2026-12-01 10:00:00', 86_138, 68_910);
        $this->order($ada, '2026-12-01 18:00:00', 78_550, 62_840);
        $this->order($ada, '2026-12-02 09:00:00', 0, 0, 'failed');   // failed: billed nothing
        $this->order($bob, '2026-12-01 12:00:00', 381_888, 305_510);
        $this->order($bob, '2026-12-01 12:00:00', null, null, 'submitted'); // unfinished: not in totals/summary

        $this->unlock();

        $this->get('/report')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Report')
                ->where('totals', ['generations' => 4, 'credit' => 546_576, 'cost' => 437_260, 'profit' => 109_316])
                ->has('summary.data', 3)
                // newest day first; then by user
                ->where('summary.data.0', ['day' => '2026-12-02', 'user' => ['id' => $ada->id, 'name' => 'Ada', 'email' => $ada->email], 'generations' => 1, 'credit' => 0, 'cost' => 0, 'profit' => 0])
                ->where('summary.data.1.day', '2026-12-01')
                ->where('summary.data.1.user.name', 'Ada')
                ->where('summary.data.1.generations', 2)
                ->where('summary.data.1.credit', 164_688)
                ->where('summary.data.1.cost', 131_750)
                ->where('summary.data.1.profit', 32_938)
                ->where('summary.data.2.user.name', 'Bob')
                ->where('summary.data.2.profit', 76_378)
                // every order is in the generations list, newest first, incl. the unfinished one
                ->has('generations.data', 5)
                ->where('generations.data.0.status', 'submitted')
                ->where('generations.data.0.credit', null)
                ->where('generations.data.0.profit', null)
                ->where('generations.data.1.user.name', 'Bob')
                ->where('generations.data.1.profit', 76_378));
    }

    public function test_both_tables_are_paginated_independently(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 25) as $day) {
            $this->order($user, sprintf('2026-11-%02d 10:00:00', $day), 1_000, 800);
        }

        $this->unlock();

        $this->get('/report')->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 20)->where('generations.last_page', 2)->where('generations.total', 25)
            ->has('summary.data', 20)->where('summary.last_page', 2)->where('summary.total', 25));

        $this->get('/report?page=2')->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 5)->where('generations.current_page', 2)
            ->has('summary.data', 20)->where('summary.current_page', 1));

        $this->get('/report?summary_page=2')->assertInertia(fn (Assert $page) => $page
            ->has('summary.data', 5)->where('summary.data.4.day', '2026-11-01')
            ->where('generations.current_page', 1));
    }

    public function test_lock_closes_the_report(): void
    {
        $this->unlock();
        $this->get('/report')->assertInertia(fn (Assert $page) => $page->component('Report'));

        $this->post('/report/lock')->assertRedirect('/report');
        $this->get('/report')->assertInertia(fn (Assert $page) => $page->component('ReportLogin'));
    }
}
