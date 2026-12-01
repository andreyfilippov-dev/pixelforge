<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Balance top-ups: one row per top-up. Balance = sum(amount) - sum(orders.user_price).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            // Restricts deleting a user who has transactions (financial records are kept).
            $table->foreignId('user_id')->constrained();
            // Amount added, in micro-units (amount × 1,000,000): 10990000 = 10.99.
            $table->bigInteger('amount');
            $table->timestamp('topped_up_at')->useCurrent();

            $table->index(['user_id', 'topped_up_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
