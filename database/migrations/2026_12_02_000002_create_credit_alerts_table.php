<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per credit notice sent (spec 035, FR-024). The unique key is what
 * makes "once per threshold per period" hold when two debits cross it at once.
 * `arm` moves on when a grant lifts the account back above a threshold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_group_id')->constrained()->cascadeOnDelete();
            $table->string('period_key');
            $table->smallInteger('threshold');
            $table->integer('arm');
            $table->timestamp('sent_at');

            $table->unique(['hotel_group_id', 'period_key', 'threshold', 'arm']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_alerts');
    }
};
