<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /report — revenue (what users were charged), provider costs (what Pixelforge charged us) and profit,
 * per day and user, plus every generation. Protected by REPORT_PASSWORD; disabled while it's empty.
 * Amounts are micro-units (× 1,000,000). "Day" = the day a generation finished (when it's billed), in app time.
 */
class ReportController extends Controller
{
    private const SESSION_KEY = 'report_unlocked';

    private const PER_PAGE = 20;

    public function show(Request $request): Response
    {
        $this->ensureEnabled();

        if (! $request->session()->get(self::SESSION_KEY)) {
            return Inertia::render('ReportLogin');
        }

        return Inertia::render('Report', [
            'currency' => config('app.currency'),
            'totals' => $this->totals(),
            'summary' => $this->summary(),
            'generations' => $this->generations(),
        ]);
    }

    public function unlock(Request $request): RedirectResponse
    {
        $this->ensureEnabled();

        $password = (string) $request->validate(['password' => ['required', 'string']])['password'];

        if (! hash_equals((string) config('app.report_password'), $password)) {
            throw ValidationException::withMessages(['password' => 'Wrong password.']);
        }

        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, true);

        return redirect()->route('report');
    }

    public function lock(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('report');
    }

    private function ensureEnabled(): void
    {
        abort_if(config('app.report_password') === '', 404);
    }

    /**
     * @return array{generations: int, credit: int, cost: int, profit: int}
     */
    private function totals(): array
    {
        $row = $this->priced()->selectRaw('count(*) as generations, coalesce(sum(user_price), 0) as credit, coalesce(sum(real_price), 0) as cost')->first();

        return [
            'generations' => (int) $row->generations,
            'credit' => (int) $row->credit,
            'cost' => (int) $row->cost,
            'profit' => (int) $row->credit - (int) $row->cost,
        ];
    }

    /**
     * One row per day and user (finished generations only).
     */
    private function summary(): array
    {
        $page = $this->priced()
            ->selectRaw('DATE(completed_at) as day, user_id, count(*) as generations, sum(user_price) as credit, sum(real_price) as cost')
            ->groupByRaw('DATE(completed_at), user_id')
            ->orderByDesc('day')
            ->orderBy('user_id')
            ->paginate(self::PER_PAGE, pageName: 'summary_page')
            ->withQueryString();

        $users = User::whereIn('id', collect($page->items())->pluck('user_id'))->get(['id', 'name', 'email'])->keyBy('id');

        return $page->through(fn (object $row) => [
            'day' => $row->day,
            'user' => $this->userLabel($users[$row->user_id] ?? null),
            'generations' => (int) $row->generations,
            'credit' => (int) $row->credit,
            'cost' => (int) $row->cost,
            'profit' => (int) $row->credit - (int) $row->cost,
        ])->toArray();
    }

    /**
     * Every generation (order), newest first.
     */
    private function generations(): array
    {
        return Order::with('user:id,name,email')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, pageName: 'page')
            ->withQueryString()
            ->through(fn (Order $order) => [
                'id' => $order->id,
                'created_at' => $order->created_at?->toIso8601String(),
                'completed_at' => $order->completed_at?->toIso8601String(),
                'user' => $this->userLabel($order->user),
                'prompt' => $order->prompt,
                'status' => $order->status->value,
                'generation_status' => $order->generation_status,
                'size' => $order->size,
                'quality' => $order->quality,
                'attempts' => $order->attempts,
                'credit' => $order->user_price,
                'cost' => $order->real_price,
                'profit' => $order->user_price !== null && $order->real_price !== null ? $order->user_price - $order->real_price : null,
            ])->toArray();
    }

    /** Finished, priced generations. */
    private function priced()
    {
        return DB::table('orders')->whereNotNull('user_price')->whereNotNull('real_price')->whereNotNull('completed_at');
    }

    private function userLabel(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email] : null;
    }
}
