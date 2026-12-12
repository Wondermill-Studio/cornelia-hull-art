<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A piece's authored thumbnail (docs/plans/thumbnail-authoring.md): at most
 * one row per piece. It only adds a table: a piece without a row is shown
 * in lists by its cover photograph, exactly as before.
 *
 * - The row is a definition, never a picture: which of the piece's
 *   photographs it is cut from, the crop as fractions (0 to 1) of that
 *   photograph the right way up, the proportions she chose (a hint for the
 *   editor), an optional mask, and whether the source photograph is left
 *   out of the piece's ordinary photographs.
 * - `rendered` says what is on the derivatives disk (the source, the crop
 *   and the true pixel sizes it was made with, and a key that changes when
 *   any of them does); the render columns are those of `photographs`.
 * - `public_token`: the folder of its public copies; a new one with every
 *   render, so an address never serves an earlier crop.
 * - Both foreign keys RESTRICT, as everywhere: nothing here is deleted by
 *   deleting something else (pieces and photographs are only ever trashed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('artwork_thumbnails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('artwork_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('photograph_id')->constrained()->restrictOnDelete();

            $table->decimal('crop_x', 7, 6);
            $table->decimal('crop_y', 7, 6);
            $table->decimal('crop_width', 7, 6);
            $table->decimal('crop_height', 7, 6);
            $table->string('preset', 20)->default('free');
            $table->json('mask')->nullable();
            $table->boolean('hides_source')->default(false);

            $table->json('rendered')->nullable();
            $table->string('render_state', 20)->default('pending');
            $table->string('render_error')->nullable();
            $table->unsignedTinyInteger('render_attempts')->default(0);
            $table->timestamp('rendered_at')->nullable();

            $table->char('public_token', 32)->unique();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('artwork_thumbnails');
    }
};
