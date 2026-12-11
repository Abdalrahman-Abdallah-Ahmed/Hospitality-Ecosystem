<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 039, User Story 4: what a user sees of each of their sessions. The IP
| and device it signed in from, and the IP it was last used from.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('device_name', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['ip_address', 'last_ip', 'user_agent', 'device_name']);
        });
    }
};
