<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files uploaded to import rooms, activities or sales, and how each hotel last
 * matched its columns and names (spec 055).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_id')->constrained()->cascadeOnDelete();
            $table->string('kind');                                        // App\Enums\ImportKind
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('file_name');
            $table->string('file_path')->nullable();                       // null once the file is deleted
            $table->jsonb('sheets');                                       // [{name, last_row, rows}]
            $table->jsonb('options')->nullable();                          // the last confirmed request
            $table->string('status')->default('waiting');                  // App\Enums\ImportUploadStatus
            $table->jsonb('result')->nullable();                           // the latest check or import
            $table->timestamp('expires_at');
            $table->timestamps();                                          // no softDeletes: hotel data that must really go

            $table->index(['hotel_id', 'kind', 'expires_at']);
        });

        Schema::create('import_matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->unsignedSmallInteger('header_row');
            $table->jsonb('columns');                                      // normalized heading => field or null
            $table->jsonb('names');                                        // field => {name => value}
            $table->string('date_order')->nullable();                      // null = never said
            $table->string('decimal_mark')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['hotel_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_matches');
        Schema::dropIfExists('import_uploads');
    }
};
