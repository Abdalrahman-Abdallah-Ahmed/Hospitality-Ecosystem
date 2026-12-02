<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra AI credits sold on top of a plan (spec 034, D24). Buying one is the
 * credit ledger's work (SPEC-111); this is only what is offered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('topup_packs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->unsignedInteger('credits');
            // Net of VAT, in the currency's minor unit (piastres for EGP).
            $table->unsignedBigInteger('price_minor');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('validity_months')->default(12);
            $table->string('status')->default('draft');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topup_packs');
    }
};
