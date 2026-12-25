<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A hotel accepts other currencies beside its own, and a reservation
     * payment says how much of the reservation it covers (spec 052). No
     * backfill: there is only test data.
     */
    public function up(): void
    {
        Schema::table('hotels', function (Blueprint $table) {
            $table->json('accepted_currencies')->default('[]');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('covered_amount', 12, 2)->nullable();
            $table->string('covered_currency', 3)->nullable();
        });

        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_covered_amount_with_reservation CHECK ((reservation_id IS NULL) = (covered_amount IS NULL))');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_covered_currency_with_reservation CHECK ((reservation_id IS NULL) = (covered_currency IS NULL))');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_covered_amount_positive CHECK (covered_amount > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_covered_amount_with_reservation');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_covered_currency_with_reservation');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_covered_amount_positive');

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['covered_amount', 'covered_currency']);
        });

        Schema::table('hotels', function (Blueprint $table) {
            $table->dropColumn('accepted_currencies');
        });
    }
};
