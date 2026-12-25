<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The transactions ledger becomes a simple list of sales (spec 049). It
     * was never switched on and holds no production data, so its rows are not
     * converted.
     */
    public function up(): void
    {
        Schema::dropIfExists('transactions');

        Schema::create('sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_id')->constrained()->cascadeOnDelete();

            $table->string('item');
            $table->string('category');                      // App\Enums\SaleCategory
            $table->decimal('amount', 12, 2);                // what was received
            $table->string('currency', 3);
            $table->timestamp('sold_at');

            $table->foreignUuid('stay_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('guest_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('room_id')->nullable()->constrained()->nullOnDelete();   // the room at the time of sale
            $table->foreignUuid('booking_id')->nullable()->constrained()->nullOnDelete();

            $table->string('receipt_number', 100)->nullable();
            $table->string('source');                        // App\Enums\SaleSource
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();

            $table->timestamps();   // no soft deletes: a mistake is voided, never removed

            // Voided rows count too, so a voided import does not come back.
            $table->unique(['hotel_id', 'receipt_number']);
            $table->index(['hotel_id', 'sold_at']);
            $table->index('guest_id');
        });

        // A booking is paid when it has a sale that is not voided: one at most,
        // also when two people mark it at the same moment.
        DB::statement('CREATE UNIQUE INDEX sales_one_active_per_booking ON sales (booking_id) WHERE voided_at IS NULL');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_void_has_reason CHECK ((voided_at IS NULL) = (void_reason IS NULL))');
    }

    /**
     * Drops the sales. The old transactions table is not rebuilt.
     */
    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
