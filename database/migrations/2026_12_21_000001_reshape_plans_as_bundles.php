<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plans as bundles (spec 045): one monthly price for the whole account instead
 * of room-count bands per hotel, and a room limit per hotel instead of per
 * account. The deploy workflow runs this unattended on databases that hold
 * data, so it converts what is there and never refuses because of it: the
 * price is the first band's fee, every order line keeps its amounts, and a
 * missing key or reference falls back to a default instead of stopping.
 */
return new class extends Migration
{
    /** Where a subscription's copy of terms lives. */
    private const TERMS = [
        ['subscriptions', 'terms'],
        ['subscriptions', 'pending_terms'],
        ['subscription_periods', 'terms'],
    ];

    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $table) {
            $table->bigInteger('price_minor')->nullable();
        });

        DB::statement('UPDATE plan_versions SET price_minor = '.$this->firstFee('bands'));
        DB::statement('ALTER TABLE plan_versions ALTER COLUMN price_minor SET NOT NULL');

        Schema::table('plan_versions', function (Blueprint $table) {
            $table->dropColumn('bands');
            $table->renameColumn('max_rooms', 'max_rooms_per_hotel');
        });

        foreach (self::TERMS as [$table, $column]) {
            $this->convertTerms($table, $column);
        }

        $this->convertOrderLines();
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->foreignUuid('hotel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('hotel_name')->nullable();
            $table->unsignedInteger('room_count')->default(0);
            $table->unsignedInteger('band_min_rooms')->default(0);
            $table->unsignedInteger('band_max_rooms')->nullable();
        });

        DB::statement('UPDATE order_lines SET hotel_name = plan_name');
        DB::statement('ALTER TABLE order_lines ALTER COLUMN hotel_name SET NOT NULL');
        DB::statement('ALTER TABLE order_lines ALTER COLUMN room_count DROP DEFAULT');
        DB::statement('ALTER TABLE order_lines ALTER COLUMN band_min_rooms DROP DEFAULT');

        Schema::table('order_lines', function (Blueprint $table) {
            $table->dropColumn(['plan_name', 'plan_version', 'from_plan_name']);
        });

        foreach (self::TERMS as [$table, $column]) {
            DB::statement("UPDATE {$table} SET {$column} = ({$column} - 'price_minor' - 'plan_name' - 'max_rooms_per_hotel') || jsonb_build_object(
                'bands', jsonb_build_array(jsonb_build_object('min_rooms', 0, 'max_rooms', NULL::jsonb, 'fee_minor', COALESCE(({$column}->>'price_minor')::numeric::bigint, 0))),
                'max_rooms', {$column}->'max_rooms_per_hotel'
            ) WHERE {$column} IS NOT NULL AND jsonb_typeof({$column}) = 'object'");
        }

        Schema::table('plan_versions', function (Blueprint $table) {
            $table->jsonb('bands')->nullable();
            $table->renameColumn('max_rooms_per_hotel', 'max_rooms');
        });

        // One open band at the price.
        DB::statement("UPDATE plan_versions SET bands = jsonb_build_array(jsonb_build_object('min_rooms', 0, 'max_rooms', NULL::jsonb, 'fee_minor', price_minor))");
        DB::statement('ALTER TABLE plan_versions ALTER COLUMN bands SET NOT NULL');

        Schema::table('plan_versions', fn (Blueprint $table) => $table->dropColumn('price_minor'));
    }

    /** The fee of the first band of a jsonb column, or 0 when it has none (an expression). */
    private function firstFee(string $column): string
    {
        return "CASE WHEN jsonb_typeof({$column}->0->'fee_minor') = 'number' THEN ({$column}->0->>'fee_minor')::numeric::bigint ELSE 0 END";
    }

    private function convertTerms(string $table, string $column): void
    {
        $first = $this->firstFee("{$column}->'bands'");

        DB::statement("UPDATE {$table} SET {$column} = ({$column} - 'bands' - 'max_rooms') || jsonb_build_object(
            'price_minor', {$first},
            'plan_name', COALESCE((SELECT name FROM plans WHERE code = {$column}->>'plan_code' LIMIT 1), {$column}->>'plan_code', 'Plan'),
            'max_rooms_per_hotel', {$column}->'max_rooms'
        ) WHERE {$column} IS NOT NULL AND jsonb_typeof({$column}) = 'object'");
    }

    /**
     * Each line keeps its fee, proration and net. Its plan is found through the
     * order's period, else the period the order started, else the pending
     * choice it belongs to, else the subscription's plan.
     */
    private function convertOrderLines(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->string('plan_name')->nullable();
            $table->unsignedInteger('plan_version')->nullable();
            $table->string('from_plan_name')->nullable();
        });

        DB::statement("UPDATE order_lines l SET
                plan_name = COALESCE(pl.name, 'Plan'),
                plan_version = COALESCE(pv.version, 1)
            FROM (
                SELECT l2.id AS line_id, COALESCE(
                    (SELECT p.plan_version_id FROM subscription_periods p WHERE p.id = o.subscription_period_id),
                    (SELECT p.plan_version_id FROM subscription_periods p WHERE p.order_id = o.id LIMIT 1),
                    (SELECT s.pending_plan_version_id FROM subscriptions s WHERE s.pending_order_id = o.id LIMIT 1),
                    (SELECT s.plan_version_id FROM subscriptions s WHERE s.id = o.subscription_id)
                ) AS version_id
                FROM order_lines l2 JOIN orders o ON o.id = l2.order_id
            ) src
            LEFT JOIN plan_versions pv ON pv.id = src.version_id
            LEFT JOIN plans pl ON pl.id = pv.plan_id
            WHERE l.id = src.line_id");

        DB::statement('ALTER TABLE order_lines ALTER COLUMN plan_name SET NOT NULL');
        DB::statement('ALTER TABLE order_lines ALTER COLUMN plan_version SET NOT NULL');

        Schema::table('order_lines', function (Blueprint $table) {
            $table->dropColumn(['hotel_id', 'hotel_name', 'room_count', 'band_min_rooms', 'band_max_rooms']);
        });
    }
};
