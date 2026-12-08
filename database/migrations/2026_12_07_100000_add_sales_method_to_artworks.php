<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * How a piece is offered, apart from whether it can be had (D-178): at a
 * fixed price, or shown only. An auction may be a third way one day.
 *
 * Every piece there is becomes "fixed_price", which is how every piece has
 * behaved until now: Available asks for a price, and nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('artworks', function (Blueprint $table) {
            $table->string('sales_method', 20)->default('fixed_price')->after('availability');
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100000_add_sales_method_to_artworks');

        Schema::table('artworks', function (Blueprint $table) {
            $table->dropColumn('sales_method');
        });
    }
};
