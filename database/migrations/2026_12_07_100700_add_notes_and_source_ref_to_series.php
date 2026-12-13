<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Made-to-order series, work package 6 (D-174).
 *
 * - `accepts_notes`: whether a buyer may write a note with a piece from
 *   this series. On unless she turns it off.
 * - `note_prompt`: her own words above the note's box ("Anything you would
 *   like me to know?"); empty, the site's own words are used.
 * - `source_ref`: where a series came from when it was not made by hand in
 *   the studio, as `artworks.source_ref` says for a piece. Only the
 *   development samples use it (App\Demo\SampleSeries), to find their own
 *   series again and never touch another.
 *
 * Adds columns only; safe on a table with rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('series', function (Blueprint $table) {
            $table->boolean('accepts_notes')->default(true)->after('lead_time');
            $table->string('note_prompt', 200)->nullable()->after('accepts_notes');
            $table->string('source_ref', 100)->nullable()->unique()->after('sort_order');
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100700_add_notes_and_source_ref_to_series');

        Schema::table('series', function (Blueprint $table) {
            $table->dropUnique(['source_ref']);
            $table->dropColumn(['accepts_notes', 'note_prompt', 'source_ref']);
        });
    }
};
