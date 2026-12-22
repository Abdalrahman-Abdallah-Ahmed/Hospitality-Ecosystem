<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What happens to an activity booking after it is made (spec 048): whether it
 * waits for staff, and what its guest was told about each change.
 *
 * No backfill: bookings made before this never waited for an answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestampTz('approval_requested_at')->nullable();   // a concierge booking that waited for staff
            $table->timestampTz('auto_confirmed_at')->nullable();       // a concierge booking the hotel's setting confirmed at once
            $table->timestampTz('approval_reminder_at')->nullable();    // when staff's one reminder is due; null once sent
        });

        DB::statement('CREATE INDEX bookings_approval_reminder_index ON bookings (hotel_id, approval_reminder_at) WHERE approval_reminder_at IS NOT NULL');

        Schema::table('guests', function (Blueprint $table) {
            $table->boolean('email_from_chat')->default(false);         // typed in chat: never identifies the guest
        });

        Schema::create('booking_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('guest_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch_id')->index();                          // rows sent as one message
            $table->string('kind');                                     // App\Enums\BookingUpdateKind
            $table->string('status')->default('pending');               // App\Enums\BookingUpdateStatus
            $table->string('whatsapp')->nullable();                     // App\Enums\BookingUpdateOutcome
            $table->string('email')->nullable();                        // App\Enums\BookingUpdateOutcome
            $table->text('guest_note')->nullable();
            $table->jsonb('previous_schedule')->nullable();             // `moved`: what the guest last knew
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('settled_at')->nullable();
            $table->timestampsTz();

            $table->index(['booking_id', 'id']);
        });

        $outcomes = "'sending', 'sent', 'failed', 'off', 'window_closed', 'no_address'";

        DB::statement("ALTER TABLE booking_updates ADD CONSTRAINT booking_updates_kind_check CHECK (kind IN ('confirmed', 'declined', 'moved', 'cancelled', 'cancelled_on_request', 'reservation_ended', 'cancellation_declined'))");
        DB::statement("ALTER TABLE booking_updates ADD CONSTRAINT booking_updates_status_check CHECK (status IN ('pending', 'sending', 'told', 'not_told', 'superseded'))");
        DB::statement("ALTER TABLE booking_updates ADD CONSTRAINT booking_updates_whatsapp_check CHECK (whatsapp IN ({$outcomes}))");
        DB::statement("ALTER TABLE booking_updates ADD CONSTRAINT booking_updates_email_check CHECK (email IN ({$outcomes}))");
        DB::statement("CREATE INDEX booking_updates_unsettled_index ON booking_updates (hotel_id, created_at) WHERE status IN ('pending', 'sending')");
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_updates');

        Schema::table('guests', function (Blueprint $table) {
            $table->dropColumn('email_from_chat');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['approval_requested_at', 'auto_confirmed_at', 'approval_reminder_at']);
        });
    }
};
