<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One subscription per account (spec 034). `terms` is a copy of what was sold,
 * so a catalogue edit never changes an existing customer's price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_group_id')->unique()->constrained()->restrictOnDelete();
            $table->string('state')->index();
            $table->foreignUuid('plan_version_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->jsonb('terms')->nullable();
            $table->boolean('has_custom_terms')->default(false);

            $table->timestamp('trial_ends_at')->nullable();
            $table->unsignedInteger('trial_credit_allowance')->default(0);
            $table->unsignedInteger('trial_hotel_limit')->default(1);
            $table->jsonb('trial_reminders_sent')->default('[]');

            // The paid cycle's start. Every period end is computed from it.
            $table->timestamp('period_anchor_at')->nullable();
            $table->uuid('current_period_id')->nullable();

            // A plan chosen from trial or expired, waiting for its first order to be paid.
            $table->foreignUuid('pending_plan_version_id')->nullable()->constrained('plan_versions')->restrictOnDelete();
            $table->jsonb('pending_terms')->nullable();
            $table->uuid('pending_order_id')->nullable();

            $table->foreignUuid('scheduled_plan_version_id')->nullable()->constrained('plan_versions')->restrictOnDelete();
            $table->foreignUuid('migrate_to_plan_version_id')->nullable()->constrained('plan_versions')->restrictOnDelete();

            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamps();
        });

        DB::statement("CREATE INDEX subscriptions_trial_ends_at_index ON subscriptions (trial_ends_at) WHERE state = 'trial'");
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
