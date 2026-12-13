<?php

use App\Support\StudioRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Messages sent through the public Contact form (D-146). Everything in a
 * row was typed by a stranger: plain text, shown escaped, never as markup.
 * Nothing else about the visitor is kept: no network address, no browser.
 *
 * The piece asked about is a link that is cleared, not a reason to refuse,
 * if the piece's row ever goes (pieces are only ever trashed, D-064).
 *
 * The studio's "Messages" screen needs a permission of its own; the roles
 * are brought up to date here so that a deploy needs no extra step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('email', 254);
            $table->text('message');
            $table->foreignId('artwork_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->index(['handled_at', 'created_at']);
            $table->index('created_at');
        });

        StudioRoles::sync();
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiries');
    }
};
