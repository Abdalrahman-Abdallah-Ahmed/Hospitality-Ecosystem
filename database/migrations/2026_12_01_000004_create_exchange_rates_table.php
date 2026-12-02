<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * USD per unit of a plan currency, entered by a super admin (spec 034). Used
 * only for margin: AI cost is in USD, revenue in the plan currency. Append
 * only; the rate for a day is the latest one effective on or before it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('currency', 3);
            $table->decimal('usd_per_unit', 18, 8);
            $table->date('effective_from');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['currency', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
