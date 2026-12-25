<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A sale may pay part of a reservation (spec 051). The foreign key has no
     * delete action: reservations are only soft deleted, and removing a whole
     * hotel still cascades to both tables, which RESTRICT would refuse.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignUuid('reservation_id')->nullable()->constrained();
            $table->index('reservation_id');
        });

        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_rooms_has_reservation CHECK ((category = 'rooms') = (reservation_id IS NOT NULL))");
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_one_thing_paid CHECK (booking_id IS NULL OR reservation_id IS NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_rooms_has_reservation');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_one_thing_paid');

        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reservation_id');
        });
    }
};
