<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many AI credits each action costs (spec 034, D20). Versioned and frozen
 * once published, so a subscription's copy of the rates never drifts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_rate_sets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedInteger('version')->unique();
            // { "<meter feature code>": credits, "whatsapp_outbound": credits }
            $table->jsonb('rates');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_rate_sets');
    }
};
