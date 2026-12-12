<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Collections become manageable in Site settings, as subjects are: one that
 * is removed is kept (D-064), with its pieces still pointing at it, and can
 * be brought back. This adds only the column that marks a removed one; no
 * collection and no piece is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    /**
     * Without the column a removed collection would count as one that is
     * showing again. Its row and its pieces are untouched either way.
     */
    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
