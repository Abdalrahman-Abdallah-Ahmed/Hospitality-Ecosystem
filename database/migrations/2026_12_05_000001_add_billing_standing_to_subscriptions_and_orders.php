<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing standing (spec 036): the grace and billing-suspension dates on a
 * subscription, and when each platform order falls overdue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestampTz('grace_started_at')->nullable();
            $table->timestampTz('grace_ends_at')->nullable()->index();
            $table->timestampTz('billing_suspended_at')->nullable();
            $table->timestampTz('billing_suspension_ends_at')->nullable()->index();
            $table->jsonb('billing_notices_sent')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestampTz('due_at')->nullable();
        });

        DB::statement('create index orders_unpaid_due_at_index on orders (hotel_group_id, due_at) where paid_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists orders_unpaid_due_at_index');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('due_at');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex(['grace_ends_at']);
            $table->dropIndex(['billing_suspension_ends_at']);
            $table->dropColumn(['grace_started_at', 'grace_ends_at', 'billing_suspended_at', 'billing_suspension_ends_at', 'billing_notices_sent']);
        });
    }
};
