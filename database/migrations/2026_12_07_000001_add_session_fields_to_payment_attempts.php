<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 038: the provider page of a payment attempt and when it closes, so an
| open page is given back instead of opening a second one (FR-002a), and
| pending attempts are checked with the provider until a while after it
| closed (FR-009, FR-010).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->text('checkout_url')->nullable();
            $table->timestampTz('expires_at')->nullable();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->dropIndex(['status', 'expires_at']);
            $table->dropColumn(['checkout_url', 'expires_at']);
        });
    }
};
