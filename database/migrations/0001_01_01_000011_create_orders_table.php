<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per image the user asked for: the source of truth for the generations list, the balance and the report.
 * Money columns are micro-units (amount × 1,000,000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            // Restricts deleting a user who still has orders.
            $table->foreignId('user_id')->constrained();
            // pending | submitted | completed | failed
            $table->string('status')->index();
            // How many times the generation was requested (1 + retries).
            $table->unsignedInteger('attempts')->default(1);
            // hash('xxh3', request content): 16 hex characters, used to block duplicate requests.
            $table->char('hashsum', 16)->nullable()->index();
            // Last request sent to Pixelforge, {"headers": {...}, "body": {...}}, and its latest response.
            $table->json('request_data');
            $table->json('response_data')->nullable();
            // Most the generation can cost (from the confirmed pricing), what Pixelforge charged, and what the user pays
            // (real_price + APP_MARKUP_PERCENT).
            $table->bigInteger('estimated_price')->nullable();
            $table->bigInteger('real_price')->nullable();
            $table->bigInteger('user_price')->nullable();
            // The current Pixelforge generation (gen_...) and its data.
            $table->string('generation_id')->nullable()->unique();
            $table->string('generation_status')->nullable()->index(); // queued | processing | succeeded | failed
            $table->text('prompt')->nullable();
            $table->string('size')->nullable();
            $table->string('quality')->nullable();
            $table->json('reference_images')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->json('usage')->nullable();
            $table->json('rates')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
