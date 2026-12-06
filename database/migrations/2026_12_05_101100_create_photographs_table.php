<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One row per photograph of a piece or picture of a page (plan sections 5
 * and 6). The files themselves are on the photo disks (config/photos.php);
 * the media library's own table is not used (work package 6 found that the
 * library deletes source files on several paths).
 *
 * - A photograph belongs to exactly one piece or one page: two foreign keys,
 *   exactly one set (checked by the database). Both RESTRICT, so the
 *   database refuses to delete a piece or page that has photographs, as it
 *   does for print options (D-064).
 * - Removing a photograph is a soft delete (`deleted_at`); it is shown under
 *   "Removed photos" and can be restored. `state` is live or staged (a
 *   photograph added to a piece on the site, held until Save; D-082).
 * - `replaced_by_id`: on a removed photograph, the one that replaced it; on
 *   a live one of a piece on the site, the replacement waiting for her Save.
 * - `upload_id`: the client's id for the upload that made it, unique, so a
 *   retried upload never makes a second photograph.
 * - `public_token`: the random folder name of its public copies; a new one
 *   is drawn every time the copies are withdrawn (PhotoPublisher).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photographs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('artwork_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('page_id')->nullable()->constrained()->restrictOnDelete();

            $table->string('state', 20)->default('live');
            $table->unsignedInteger('position')->default(0);
            $table->string('label', 100)->nullable();
            $table->text('alt_text')->nullable();

            // The source, as uploaded (plan section 6, "Recorded for every photograph").
            $table->string('source_path')->unique();
            $table->string('original_name');
            $table->string('mime_type', 40);
            $table->unsignedBigInteger('byte_size');
            $table->char('checksum_sha256', 64);
            // Pixel size after the orientation flag is applied.
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            // Stable identifier in an outside catalog, for the Phase 6 import (D-084).
            $table->string('source_ref')->nullable()->unique();

            // The generated sizes: pending, regenerating, ready or failed, and their true pixel sizes.
            $table->string('sizes_state', 20)->default('pending');
            $table->json('sizes')->nullable();
            $table->string('sizes_error')->nullable();
            $table->unsignedTinyInteger('sizes_attempts')->default(0);
            $table->timestamp('sizes_generated_at')->nullable();

            $table->char('public_token', 32)->unique();
            $table->foreignId('replaced_by_id')->nullable()->constrained('photographs')->restrictOnDelete();
            $table->uuid('upload_id')->nullable()->unique();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['artwork_id', 'deleted_at', 'position']);
            $table->index(['page_id', 'deleted_at', 'position']);
            $table->index('checksum_sha256');
        });

        DB::statement('ALTER TABLE photographs ADD CONSTRAINT photographs_one_owner CHECK ((artwork_id IS NULL) <> (page_id IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('photographs');
    }
};
