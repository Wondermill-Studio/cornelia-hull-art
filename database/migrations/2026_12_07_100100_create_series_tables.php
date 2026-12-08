<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Made-to-order series (plan section 9, D-171, D-173): a predefined
 * collection (Farmyard Animals), its styles (Pig, Sheep, Chicken) and its
 * other choices. Called "series" everywhere, never "theme", which means
 * the site's visual themes.
 *
 * - A series is a listing like a piece: draft, on the site or hidden; an
 *   address made at first publication that never changes; a lock version
 *   and last save for the studio's save contract; trashed, never deleted.
 * - A series has photographs as a piece or a page has: `photographs` gains
 *   a third owner column, and its rule becomes "exactly one of the three".
 * - `photograph_series_style` says which of the series' photographs show
 *   which style. One photograph may show several; no file is stored twice.
 * - Price adjustments are whole cents and may be negative.
 * - As everywhere in the catalog the foreign keys are RESTRICT (D-064).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('series', function (Blueprint $table) {
            $table->id();
            // A draft may be saved before it has a title.
            $table->string('title')->default('');
            // NULL until first published; then permanent, as for a piece (D-084).
            $table->string('slug')->nullable()->unique();
            $table->text('summary')->nullable();
            $table->longText('description')->nullable();
            $table->string('status', 20)->default('draft');
            // direct: bought like anything else. approved_first: a request,
            // then a quote. The cautious one is the default.
            $table->string('order_mode', 20)->default('approved_first');
            $table->unsignedInteger('base_price_cents')->nullable();
            // In her words ("About three weeks"); nothing is promised by the site.
            $table->string('lead_time')->nullable();
            $table->unsignedInteger('sort_order')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->uuid('last_save_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'deleted_at']);
        });

        Schema::create('series_styles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('series_id')->constrained('series')->restrictOnDelete();
            $table->string('label', 100);
            $table->integer('price_adjustment_cents')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['series_id', 'label']);
        });

        Schema::create('series_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('series_id')->constrained('series')->restrictOnDelete();
            // The choice it belongs to ("Size"), and the answer ("Large").
            $table->string('group_label', 100);
            $table->string('label', 100);
            $table->integer('price_adjustment_cents')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['series_id', 'group_label', 'label']);
        });

        DB::statement('ALTER TABLE photographs DROP CONSTRAINT photographs_one_owner');

        Schema::table('photographs', function (Blueprint $table) {
            $table->foreignId('series_id')->nullable()->after('page_id')->constrained('series')->restrictOnDelete();
            $table->index(['series_id', 'deleted_at', 'position']);
        });

        DB::statement('ALTER TABLE photographs ADD CONSTRAINT photographs_one_owner CHECK ((artwork_id IS NOT NULL) + (page_id IS NOT NULL) + (series_id IS NOT NULL) = 1)');

        Schema::create('photograph_series_style', function (Blueprint $table) {
            $table->foreignId('series_style_id')->constrained('series_styles')->restrictOnDelete();
            $table->foreignId('photograph_id')->constrained()->restrictOnDelete();
            // The order within the style; its first is shown as the main one.
            $table->unsignedInteger('position')->default(0);

            $table->primary(['series_style_id', 'photograph_id']);
        });
    }

    /**
     * Refused by the database while any series has a photograph: such a row
     * would have no owner left under the earlier rule.
     */
    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100100_create_series_tables');

        Schema::dropIfExists('photograph_series_style');

        DB::statement('ALTER TABLE photographs DROP CONSTRAINT photographs_one_owner');

        Schema::table('photographs', function (Blueprint $table) {
            $table->dropForeign(['series_id']);
            $table->dropIndex(['series_id', 'deleted_at', 'position']);
            $table->dropColumn('series_id');
        });

        DB::statement('ALTER TABLE photographs ADD CONSTRAINT photographs_one_owner CHECK ((artwork_id IS NULL) <> (page_id IS NULL))');

        Schema::dropIfExists('series_options');
        Schema::dropIfExists('series_styles');
        Schema::dropIfExists('series');
    }
};
