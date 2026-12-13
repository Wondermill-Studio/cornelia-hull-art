<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The identifier of the last save that changed a record (plan section 7,
 * "Autosave and recovery"). A save whose identifier is already here was
 * applied before, so it is answered as saved and not applied twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pages', 'artworks'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->uuid('last_save_id')->nullable()->after('lock_version');
            });
        }
    }

    public function down(): void
    {
        foreach (['pages', 'artworks'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('last_save_id');
            });
        }
    }
};
