<?php

namespace App\Http\Controllers;

use App\Http\Requests\TopUpBalanceRequest;
use Illuminate\Http\RedirectResponse;

class BalanceController extends Controller
{
    /**
     * Add the requested amount to the signed-in user's balance.
     *
     * NOTE: there is no payment step yet — any signed-in user can add money for free.
     * In production this must only happen after a confirmed payment (e.g. a payment provider webhook).
     */
    public function topUp(TopUpBalanceRequest $request): RedirectResponse
    {
        // The balance is the sum of the user's transactions, so recording the top-up is all it takes.
        $request->user()->transactions()->create(['amount' => $request->amountInMicros(), 'topped_up_at' => now()]);

        return back();
    }
}
