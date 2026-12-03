<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A top-up order (spec 035) names its pack and keeps a copy of what was sold,
 * so a later pack edit changes neither the order nor the credits it grants.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUuid('topup_pack_id')->nullable()->after('subscription_period_id')->constrained()->restrictOnDelete();
            $table->jsonb('topup_terms')->nullable()->after('topup_pack_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('topup_pack_id');
            $table->dropColumn('topup_terms');
        });
    }
};
