<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Free plan (spec 044): which AI features and how many hotels and rooms a
 * plan version allows, the one plan accounts fall back to after a trial, and a
 * room limit for trials. Paid versions default to every feature and no limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('is_free_fallback')->default(false);
        });

        DB::statement('CREATE UNIQUE INDEX plans_one_free_fallback ON plans (is_free_fallback) WHERE is_free_fallback AND deleted_at IS NULL');

        Schema::table('plan_versions', function (Blueprint $table) {
            $table->jsonb('ai_features')->default(DB::raw("'[\"concierge\",\"admin_advisor\",\"insights\",\"recommendations\",\"proactive\"]'::jsonb"));
            $table->unsignedInteger('max_hotels')->nullable();
            $table->unsignedInteger('max_rooms')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedInteger('trial_room_limit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn('trial_room_limit'));
        Schema::table('plan_versions', fn (Blueprint $table) => $table->dropColumn(['ai_features', 'max_hotels', 'max_rooms']));
        DB::statement('DROP INDEX IF EXISTS plans_one_free_fallback');
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('is_free_fallback'));
    }
};
