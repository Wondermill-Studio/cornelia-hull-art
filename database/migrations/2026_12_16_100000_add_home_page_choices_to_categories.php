<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What she chooses for a collection on the home page (D-305): whether it
 * is shown there, and which of its pieces stands for it.
 *
 * Every existing collection is shown and has no chosen cover, so the home
 * page is as it was: each collection that has pieces on the site, with its
 * first piece's picture.
 *
 * It only adds two columns. Nothing existing is changed. A piece is never
 * deleted for good (D-064); if one ever were, its collection would only go
 * back to having no chosen cover.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('on_home_page')->default(true)->after('sort_order');
            $table->foreignId('cover_artwork_id')->nullable()->after('on_home_page')->constrained('artworks')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cover_artwork_id');
            $table->dropColumn('on_home_page');
        });
    }
};
