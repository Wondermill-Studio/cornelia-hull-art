<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The catalog: categories, subjects, artworks, their subject tags and print
 * options. Money is whole cents in unsigned integers.
 *
 * Nothing here is ever hard-deleted by the application (D-064). The foreign
 * keys from print_options and artwork_subject to artworks are RESTRICT, so the
 * database itself refuses to delete a listing that still has anything attached.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('singular');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('artworks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            // A draft may be saved before it has a title, so empty is allowed.
            $table->string('title')->default('');
            // NULL until the piece is first published; then permanent (D-084).
            // A unique index allows any number of NULLs.
            $table->string('slug')->nullable()->unique();
            $table->text('summary')->nullable();
            $table->longText('description')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('availability', 20)->default('not_for_sale');
            $table->string('year', 40)->nullable();
            $table->string('medium')->nullable();
            $table->string('support')->nullable();
            $table->string('dimensions')->nullable();
            $table->unsignedInteger('price_cents')->nullable();
            $table->boolean('is_featured')->default(false);
            // Optional curation position; NULL sorts after every set value (D-083).
            $table->unsignedInteger('sort_order')->nullable();
            $table->text('private_note')->nullable();
            // Stable identifier of the piece in an outside catalog (D-084).
            $table->string('source_ref')->nullable()->unique();
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'deleted_at']);
            $table->index(['category_id', 'status']);
            $table->index(['sort_order', 'published_at']);
        });

        Schema::create('artwork_subject', function (Blueprint $table) {
            $table->foreignId('artwork_id')->constrained()->restrictOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->primary(['artwork_id', 'subject_id']);
        });

        Schema::create('print_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('artwork_id')->constrained()->restrictOnDelete();
            $table->string('label');
            $table->unsignedInteger('price_cents');
            // NULL means unlimited.
            $table->unsignedInteger('stock')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['artwork_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_options');
        Schema::dropIfExists('artwork_subject');
        Schema::dropIfExists('artworks');
        Schema::dropIfExists('subjects');
        Schema::dropIfExists('categories');
    }
};
