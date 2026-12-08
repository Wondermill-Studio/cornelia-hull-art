<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Work package 7 of Phase 5: requests, quotes and invitations to pay as
 * they are used (plan section 9, D-166).
 *
 * `requests`:
 * - `public_token`: the secret in the address of the requester's own page,
 *   kept as it is, like an order's (D-181): later emails write the address
 *   again.
 * - `quantity`: how many she asked for, of a piece from a series.
 * - `draft`: the quote Cornelia is writing, until she sends it. A draft is
 *   hers to change; a quote is written once, from the draft, when she
 *   presses "Send to the buyer". So a row of `quotes` is always something
 *   a buyer was sent, and never changes.
 * - `closed_at`, `closed_by`: closed without a quote and without an email.
 * - `requester_details_removed_at`: when her name and email address were
 *   blanked (App\Shop\Requests\RemoveRequesterDetails), if they were.
 *
 * `quotes`:
 * - `shipping_cents`: the shipping agreed, part of what was agreed. With
 *   the default: MariaDB gives existing rows 0.
 * - `lead_time`: how long the making takes, in her words.
 * - `first_opened_at`: when the invitation's page was first opened.
 * - `live_request_id`: set by the database to the request while the quote
 *   can be paid, is being withdrawn or was paid, and to nothing otherwise;
 *   unique, so a request has at most one such quote whatever the code does.
 *
 * `request_emails`: one row for each email about a request that the site
 * set out to send, as `order_emails` is for orders: `marker` is unique, so
 * each goes out once, and the row says what became of it. No address and
 * no name is kept in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requests', function (Blueprint $table) {
            $table->string('public_token', 64)->collation('utf8mb4_bin')->nullable()->unique()->after('kind');
            $table->unsignedTinyInteger('quantity')->default(1)->after('series_style_id');
            $table->json('draft')->nullable()->after('private_notes');
            $table->timestamp('closed_at')->nullable()->after('declined_at');
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('requester_details_removed_at')->nullable()->after('closed_by');
        });

        Schema::table('quotes', function (Blueprint $table) {
            $table->unsignedInteger('shipping_cents')->default(0)->after('price_cents');
            $table->string('lead_time', 200)->nullable()->after('conditions');
            $table->timestamp('first_opened_at')->nullable()->after('paid_at');
            $table->unsignedBigInteger('live_request_id')->nullable()
                ->storedAs("if(state in ('sent', 'being_withdrawn', 'paid'), request_id, null)");
            $table->unique('live_request_id');
        });

        Schema::create('request_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('recipient', 10);
            $table->string('marker', 100)->unique();
            $table->string('outcome', 20);
            $table->dateTime('created_at');

            $table->index(['request_id', 'created_at']);
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100800_add_request_pages_quote_drafts_and_request_emails');

        Schema::dropIfExists('request_emails');

        Schema::table('quotes', function (Blueprint $table) {
            $table->dropUnique(['live_request_id']);
            $table->dropColumn(['live_request_id', 'first_opened_at', 'lead_time', 'shipping_cents']);
        });

        Schema::table('requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropUnique(['public_token']);
            $table->dropColumn(['public_token', 'quantity', 'draft', 'closed_at', 'requester_details_removed_at']);
        });
    }
};
