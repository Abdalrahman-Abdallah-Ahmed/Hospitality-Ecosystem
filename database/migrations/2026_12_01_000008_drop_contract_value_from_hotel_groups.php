<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hand-filled monthly contract value stood in for revenue until
 * subscriptions existed. Margin now reads orders (spec 034, FR-029).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotel_groups', function (Blueprint $table) {
            $table->dropColumn('contract_value_monthly');
        });
    }

    public function down(): void
    {
        Schema::table('hotel_groups', function (Blueprint $table) {
            $table->decimal('contract_value_monthly', 10, 2)->nullable();
        });
    }
};
