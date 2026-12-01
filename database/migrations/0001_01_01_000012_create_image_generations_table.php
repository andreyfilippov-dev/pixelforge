<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Pixelforge generation behind an order (retries reuse the row and increase attempt).
 * Money columns are micro-units (amount × 1,000,000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Every generation belongs to an order; an order that has generations can't be deleted.
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('attempt')->default(1); // 1 = first request, 2+ = retries
            // Sent to Pixelforge as Idempotency-Key, so repeated submits never create a second generation.
            $table->string('idempotency_key')->unique();
            // Pixelforge generation id (gen_...), set once the API accepted the request.
            $table->string('generation_id')->nullable()->unique();
            // submitting | queued | processing | succeeded | failed
            $table->string('status')->default('submitting')->index();
            $table->json('request_data')->nullable();  // what was sent to Pixelforge
            $table->json('response_data')->nullable(); // what Pixelforge answered
            $table->char('hashsum', 16)->nullable()->index();
            $table->bigInteger('estimated_price')->nullable();
            $table->bigInteger('real_price')->nullable();
            $table->bigInteger('user_price')->nullable();
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->json('usage')->nullable();
            // USD per 1M tokens this generation is billed at (fixed at creation).
            $table->json('rates')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_generations');
    }
};
