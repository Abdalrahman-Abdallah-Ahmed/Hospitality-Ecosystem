<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The AI credit ledger (spec 035). `credit_entries` is the truth and is never
 * changed; `credit_grants.remaining` and `credit_balances` are caches that
 * CreditLedger::rebuild() reproduces from the entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_group_id')->constrained()->restrictOnDelete();
            // Set only for an onboarding grant: the hotel whose knowledge work it pays for.
            $table->foreignUuid('hotel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source');
            $table->string('scope');
            $table->nullableUuidMorphs('origin'); // the subscription, period, order or hotel it came from
            $table->bigInteger('credits');
            $table->bigInteger('remaining');
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->timestamp('expired_at')->nullable();
            $table->string('idempotency_key')->unique();
            $table->text('reason')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE credit_grants ADD CONSTRAINT credit_grants_credits_check CHECK (credits >= 0 AND remaining >= 0 AND remaining <= credits)');
        DB::statement('CREATE INDEX credit_grants_spendable_index ON credit_grants (hotel_group_id, scope, expires_at) WHERE expired_at IS NULL AND remaining > 0');
        DB::statement("CREATE INDEX credit_grants_onboarding_index ON credit_grants (hotel_id) WHERE source = 'onboarding'");

        Schema::create('credit_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_group_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('hotel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->bigInteger('credits');
            // Null on a debit: the part no grant could cover (an overdraft).
            $table->foreignUuid('credit_grant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('meter_event_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('feature_code')->nullable();
            $table->bigInteger('quantity')->nullable();
            $table->integer('rate')->nullable();
            $table->uuid('credit_rate_set_id')->nullable();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['meter_event_id', 'credit_grant_id']);
            $table->index(['hotel_group_id', 'occurred_at']);
            $table->index(['hotel_group_id', 'hotel_id', 'occurred_at']);
        });

        // A replayed debit fails here rather than charging twice. Postgres treats
        // NULLs as distinct, so the overdraft part needs its own index.
        DB::statement('CREATE UNIQUE INDEX credit_entries_overdraft_unique ON credit_entries (meter_event_id) WHERE credit_grant_id IS NULL AND meter_event_id IS NOT NULL');
        DB::statement("CREATE UNIQUE INDEX credit_entries_one_expiry ON credit_entries (credit_grant_id) WHERE kind = 'expiry'");
        DB::statement("ALTER TABLE credit_entries ADD CONSTRAINT credit_entries_debit_has_meter CHECK (kind <> 'debit' OR meter_event_id IS NOT NULL)");

        Schema::create('credit_balances', function (Blueprint $table) {
            $table->foreignUuid('hotel_group_id')->primary()->constrained()->cascadeOnDelete();
            $table->bigInteger('balance')->default(0);
            $table->bigInteger('overdraft')->default(0);
            $table->string('period_key')->nullable();
            $table->timestamp('period_started_at')->nullable();
            $table->integer('alert_arm')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        DB::statement('ALTER TABLE credit_balances ADD CONSTRAINT credit_balances_overdraft_check CHECK (overdraft >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_balances');
        Schema::dropIfExists('credit_entries');
        Schema::dropIfExists('credit_grants');
    }
};
