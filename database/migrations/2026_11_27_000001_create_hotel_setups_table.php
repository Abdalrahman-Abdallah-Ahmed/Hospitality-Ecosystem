<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per hotel for the setup wizard (spec 033). A hotel with no row has
 * not been set up and has not dismissed the reminder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotel_setups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status')->default('not_completed');
            $table->string('preset')->nullable();
            $table->jsonb('answers')->nullable();
            $table->jsonb('room_plan')->nullable();
            // The ids the apply created (and teams it restored), so undo removes
            // exactly those whatever they are renamed to.
            $table->jsonb('created_records')->nullable();
            // The hotel setting columns the apply filled, emptied again on undo.
            $table->jsonb('settings_filled')->nullable();
            $table->foreignUuid('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('reminder_dismissed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_setups');
    }
};
