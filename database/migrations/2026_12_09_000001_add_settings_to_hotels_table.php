<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 039 (research R1): a hotel's own values for inheritable settings, as
| `{ "<section>": { "<field>": value } }`. A key absent here is not set by the
| hotel, so the account's value or the platform default applies.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotels', function (Blueprint $table) {
            $table->jsonb('settings')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('hotels', function (Blueprint $table) {
            $table->dropColumn('settings');
        });
    }
};
