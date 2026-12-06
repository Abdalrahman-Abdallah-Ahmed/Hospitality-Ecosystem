<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments (spec 036): attempts at the provider, confirmed payments (one per
 * order) and received provider events. Account-level and never deleted. No
 * card or provider token is stored: the owner pays on the provider's page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_group_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('order_id')->constrained()->restrictOnDelete();
            $table->string('provider');
            $table->string('trigger');
            $table->string('status');
            $table->string('provider_session_id')->nullable();
            $table->string('failure_reason')->nullable();
            $table->foreignUuid('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['order_id', 'status']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_group_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('order_id')->unique()->constrained()->restrictOnDelete();
            $table->string('method');
            $table->string('provider')->nullable();
            $table->string('reference');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestampTz('received_at');
            $table->foreignUuid('payment_attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index(['hotel_group_id', 'received_at']);
        });

        Schema::create('gateway_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider');
            $table->string('provider_event_id');
            $table->string('type');
            $table->foreignUuid('hotel_group_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('payment_attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            // What the driver normalized, so nothing outside a driver reads the payload.
            $table->string('provider_reference')->nullable();
            $table->string('failure_reason')->nullable();
            $table->string('status');
            $table->jsonb('payload');
            $table->text('error')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'provider_event_id']);
            $table->index(['status', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_attempts');
    }
};
