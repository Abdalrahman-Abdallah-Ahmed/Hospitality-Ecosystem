<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * That an event already notified a user (spec 037, FR-011): one row per
 * kind, event subject and user, inserted before the notice is sent. Pruned
 * after 90 days with the notifications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind');
            $table->string('subject', 191);
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at');

            $table->unique(['kind', 'subject', 'user_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_receipts');
    }
};
