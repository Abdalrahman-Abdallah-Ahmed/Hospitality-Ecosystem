<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per billing period (spec 034). The first is the activation and every
 * later one a renewal. Unique on its start, so a renewal can't run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_periods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('subscription_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->foreignUuid('plan_version_id')->constrained()->restrictOnDelete();
            $table->jsonb('terms');
            $table->unsignedInteger('included_credits');
            $table->uuid('order_id')->nullable();
            $table->timestamps();

            $table->unique(['subscription_id', 'starts_at']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreign('current_period_id')->references('id')->on('subscription_periods')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropForeign(['current_period_id']));
        Schema::dropIfExists('subscription_periods');
    }
};
