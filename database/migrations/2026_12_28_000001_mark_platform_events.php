<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Platform events get a mark of their own and the account they concern
     * (spec 054). "No hotel" does not mark one: shared knowledge has none
     * either, and a hard-deleted hotel's rows lose theirs.
     */
    public function up(): void
    {
        Schema::table('event_log', function (Blueprint $table) {
            $table->boolean('is_platform')->default(false);
            // No foreign key: an entry keeps the account of its moment.
            $table->uuid('hotel_group_id')->nullable();
        });

        DB::statement(<<<'SQL'
            UPDATE event_log SET is_platform = true
            WHERE hotel_id IS NULL AND (event_type LIKE 'platform.%' OR event_type LIKE 'billing.%')
        SQL);

        DB::statement('CREATE INDEX event_log_platform_index ON event_log (occurred_at, id) WHERE is_platform');
        DB::statement('CREATE INDEX event_log_platform_account_index ON event_log (hotel_group_id, occurred_at, id) WHERE is_platform');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS event_log_platform_index');
        DB::statement('DROP INDEX IF EXISTS event_log_platform_account_index');

        Schema::table('event_log', function (Blueprint $table) {
            $table->dropColumn(['is_platform', 'hotel_group_id']);
        });
    }
};
