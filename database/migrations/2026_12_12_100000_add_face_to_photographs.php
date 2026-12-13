<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Which side of a piece a photograph shows, for the home page's "Turn it
 * over" (D-297): `face` is "front", "reverse" or nothing.
 *
 * Until now the home page told the two sides apart by her working label:
 * a photograph labelled "Reverse", and the one labelled "Front" or else
 * the first of the others (D-131). So that no piece shown that way is
 * lost, each piece with a photograph labelled "Reverse" is given its two
 * sides by that same rule, once, here. A piece without a second
 * photograph is given none: a side is only ever kept as one of a pair.
 *
 * It adds a column and fills it. No label, and nothing else, is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photographs', function (Blueprint $table) {
            $table->string('face', 10)->nullable()->after('caption');
        });

        $labelled = fn (?string $label, string $word): bool => mb_strtolower(trim((string) $label)) === $word;

        $photos = DB::table('photographs')
            ->whereNotNull('artwork_id')
            ->whereNull('deleted_at')
            ->where('state', 'live')
            ->orderBy('artwork_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'artwork_id', 'label'])
            ->groupBy('artwork_id');

        foreach ($photos as $ofPiece) {
            $reverse = $ofPiece->first(fn (object $photo) => $labelled($photo->label, 'reverse'));
            $others = $ofPiece->reject(fn (object $photo) => $labelled($photo->label, 'reverse'));
            $front = $others->first(fn (object $photo) => $labelled($photo->label, 'front')) ?? $others->first();

            if ($reverse === null || $front === null) {
                continue;
            }

            DB::table('photographs')->where('id', $reverse->id)->update(['face' => 'reverse']);
            DB::table('photographs')->where('id', $front->id)->update(['face' => 'front']);
        }
    }

    public function down(): void
    {
        Schema::table('photographs', function (Blueprint $table) {
            $table->dropColumn('face');
        });
    }
};
