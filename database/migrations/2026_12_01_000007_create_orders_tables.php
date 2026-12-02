<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an account owes (spec 034): one order per period, upgrade, hotel added
 * or adjustment, with one line per hotel. Immutable once written, except for
 * being marked paid; a correction is a new adjustment order. Amounts are in
 * the currency's minor unit (piastres for EGP).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Restrict: an order is the evidence behind a payment.
            $table->foreignUuid('hotel_group_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('subscription_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('subscription_period_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->timestamp('service_from');
            $table->timestamp('service_to');
            $table->char('currency', 3);
            $table->bigInteger('net_minor');
            $table->decimal('vat_rate', 5, 4);
            $table->bigInteger('vat_minor');
            $table->bigInteger('total_minor');
            $table->string('idempotency_key')->unique();
            $table->uuid('voids_order_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('payment_reference')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['hotel_group_id', 'created_at']);
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('hotel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('hotel_name');
            $table->unsignedInteger('room_count');
            $table->unsignedInteger('band_min_rooms');
            $table->unsignedInteger('band_max_rooms')->nullable();
            $table->bigInteger('fee_minor');
            $table->unsignedBigInteger('proration_numerator');
            $table->unsignedBigInteger('proration_denominator');
            $table->bigInteger('net_minor');
            $table->timestamps();
        });

        // After create: the primary key a self-reference needs is added after the table.
        Schema::table('orders', function (Blueprint $table) {
            $table->foreign('voids_order_id')->references('id')->on('orders')->restrictOnDelete();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreign('pending_order_id')->references('id')->on('orders')->nullOnDelete();
        });

        Schema::table('subscription_periods', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_periods', fn (Blueprint $table) => $table->dropForeign(['order_id']));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropForeign(['pending_order_id']));
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
    }
};
