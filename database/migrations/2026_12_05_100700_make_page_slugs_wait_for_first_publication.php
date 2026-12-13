<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new page gets its address when it is first put on the site, made from
 * its title then, as a piece does (work package 9). Until then it has none:
 * "Add a page" makes an untitled draft at once, and an address made at that
 * moment would be "page-3" for ever.
 *
 * Addresses already made are left as they are: an address never changes once
 * made, and the system pages keep their fixed ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            // The unique index stays; it allows any number of NULLs.
            $table->string('slug')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Pages that never had an address get one made from their number, so
        // the column can be required again.
        DB::table('pages')->whereNull('slug')->orderBy('id')->each(function (object $page) {
            DB::table('pages')->where('id', $page->id)->update(['slug' => "page-{$page->id}"]);
        });

        Schema::table('pages', function (Blueprint $table) {
            $table->string('slug')->nullable(false)->change();
        });
    }
};
