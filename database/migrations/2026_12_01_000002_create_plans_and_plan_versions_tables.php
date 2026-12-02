<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is sold (spec 034). A plan is the product; a plan version is its priced
 * terms at one time, frozen once published. Editing a published plan makes a
 * new version, so existing subscribers keep what they bought.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status')->default('draft');
            $table->uuid('current_version_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plan_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->char('currency', 3);
            $table->string('billing_interval')->default('month');
            $table->unsignedInteger('included_credits');
            $table->foreignUuid('credit_rate_set_id')->constrained()->restrictOnDelete();
            // [{ "min_rooms": 0, "max_rooms": 30, "fee_minor": 150000 }, ...]; the last max_rooms is null.
            $table->jsonb('bands');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'version']);
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('plan_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plans', fn (Blueprint $table) => $table->dropForeign(['current_version_id']));
        Schema::dropIfExists('plan_versions');
        Schema::dropIfExists('plans');
    }
};
