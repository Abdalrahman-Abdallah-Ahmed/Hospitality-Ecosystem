<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What an activity's price covers, and how a booking's value came about
 * (spec 046). A booking keeps the price it was made with, so changing the
 * activity's price never changes bookings already taken.
 *
 * The two indexes serve finding a reservation's bookings, which every
 * cancellation, no-show and check-out now does.
 *
 * No backfill: a booking without `unit_price` takes its activity's price the
 * first time its value is calculated again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->string('price_basis')->default('per_person');       // App\Enums\PriceBasis
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('unit_price', 12, 2)->nullable();           // the activity's price when booked
            $table->string('price_basis')->nullable();                  // App\Enums\PriceBasis, when booked
            $table->boolean('value_entered')->default(false);           // a person typed expected_value
            $table->string('cancellation_cause')->nullable();           // App\Enums\BookingEndCause
            $table->index('stay_id');
        });

        Schema::table('stays', function (Blueprint $table) {
            $table->index('reservation_id');
        });

        DB::statement("ALTER TABLE activities ADD CONSTRAINT activities_price_basis_check CHECK (price_basis IN ('per_person', 'per_booking'))");
        DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_price_basis_check CHECK (price_basis IN ('per_person', 'per_booking'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_price_basis_check');
        DB::statement('ALTER TABLE activities DROP CONSTRAINT IF EXISTS activities_price_basis_check');

        Schema::table('stays', function (Blueprint $table) {
            $table->dropIndex(['reservation_id']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['stay_id']);
            $table->dropColumn(['unit_price', 'price_basis', 'value_entered', 'cancellation_cause']);
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('price_basis');
        });
    }
};
