<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What a visitor asked for, and what Cornelia agreed to make (plan section
 * 9). A request, a quote and a paid order are three records and are never
 * merged (D-166).
 *
 * - `requests`: about a series (with the style and choices as they were
 *   when she asked, in `chosen`) or an individual commission (the guided
 *   form's answers, in `answers`). Everything the visitor typed is plain
 *   text, shown escaped, as for a Contact message. Never deleted.
 * - `quotes`: its own copy of the description, choices, price and
 *   conditions; nothing later changes them. The invitation's token is kept
 *   only as a SHA-256 (App\Security\LinkToken), as every emailed link is.
 *
 * A link to a series or style is cleared, not a reason to refuse, should
 * its row ever go; the request has its own copy of what was chosen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('requests', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('series_id')->nullable()->constrained('series')->nullOnDelete();
            $table->foreignId('series_style_id')->nullable()->constrained('series_styles')->nullOnDelete();
            $table->json('chosen')->nullable();
            $table->json('answers')->nullable();
            $table->text('message')->nullable();
            $table->string('name', 100);
            $table->string('email', 254);
            $table->string('state', 20)->default('waiting');
            // Hers alone; never shown to the visitor.
            $table->text('private_notes')->nullable();
            // The short note sent with a refusal.
            $table->text('decline_note')->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'created_at']);
        });

        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->restrictOnDelete();
            $table->string('title');
            $table->text('description');
            $table->json('options')->nullable();
            $table->unsignedInteger('price_cents');
            $table->char('currency', 3)->default('USD');
            $table->text('conditions')->nullable();
            // DATETIME, as every required time here: a TIMESTAMP that must have
            // a value can be rewritten by the server on update, depending on
            // its settings (explicit_defaults_for_timestamp).
            $table->dateTime('valid_until');
            $table->char('token_hash', 64)->unique();
            $table->string('state', 20)->default('sent');
            $table->foreignId('replaced_by_id')->nullable()->constrained('quotes')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('being_withdrawn_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'valid_until']);
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100200_create_requests_and_quotes_tables');

        Schema::dropIfExists('quotes');
        Schema::dropIfExists('requests');
    }
};
