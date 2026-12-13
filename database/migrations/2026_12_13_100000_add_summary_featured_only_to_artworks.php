<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A piece's sentence may be kept for the home page alone (D-300).
 *
 * `summary_featured_only` is false for every existing piece, so each
 * sentence goes on being shown where it was: under the title on the
 * piece's page and beside the piece in the Featured part of the home page.
 * Ticked in the studio, the sentence is left off the piece's page.
 *
 * It only adds a column. Nothing existing is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('artworks', function (Blueprint $table) {
            $table->boolean('summary_featured_only')->default(false)->after('summary');
        });
    }

    public function down(): void
    {
        Schema::table('artworks', function (Blueprint $table) {
            $table->dropColumn('summary_featured_only');
        });
    }
};
