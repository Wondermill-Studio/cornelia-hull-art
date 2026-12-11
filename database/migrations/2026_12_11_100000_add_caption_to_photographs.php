<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A photograph's public caption, apart from its working label (D-241).
 *
 * - `label` stays exactly as it is: her own working word for a photograph
 *   ("Alternate view", "Crop", "Reverse"), seen only in the studio.
 * - `caption` is new, optional, and the only words of a photograph's that
 *   a visitor is shown beside it. Every existing photograph starts without
 *   one: no label is copied into it, since nothing says which labels were
 *   ever meant for visitors.
 *
 * It only adds a column. Nothing existing is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photographs', function (Blueprint $table) {
            $table->string('caption', 200)->nullable()->after('label');
        });
    }

    public function down(): void
    {
        Schema::table('photographs', function (Blueprint $table) {
            $table->dropColumn('caption');
        });
    }
};
