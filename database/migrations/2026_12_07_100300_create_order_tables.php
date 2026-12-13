<?php

use App\Shop\CommerceRecords;
use App\Support\StudioRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Orders and everything that keeps them honest (plan sections 5 to 8,
 * D-165, D-169). Money is whole cents in unsigned integers, in US dollars.
 * Nothing here is ever deleted by the application.
 *
 * Three rules are the database's own, so that they hold whatever the code
 * does. Each is a stored generated column that has a value only while the
 * row is live, with a unique index on it (MariaDB has no partial unique
 * index; a unique index allows any number of NULLs):
 *
 * - `reservations.live_artwork_id`: at most one held or taken reservation
 *   per original.
 * - `checkouts.live_order_id`: at most one checkout per order that is
 *   starting, open or paid.
 * - `orders.live_quote_id`: at most one order per quote that is paid or
 *   may still be paid (every payment state but "not completed").
 *
 * What an order copies it keeps: titles, descriptions, choices and prices
 * are the order's own, and its links to the listings are cleared, not a
 * reason to refuse, if a listing's row ever goes. A reservation is
 * different: while it lasts it must keep pointing at what it holds, so its
 * keys are RESTRICT.
 *
 * The buyer's name, email and address are columns of the order alone and
 * may all be empty, so that they can one day be removed without touching
 * anything else (D-168). Stored messages from the gateway hold none of it.
 *
 * Secrets and the gateway's identifiers (the page token, idempotency keys,
 * references, message identifiers) are compared exactly, byte for byte
 * (`utf8mb4_bin`); the tables' usual collation would treat "A" and "a" as
 * the same.
 *
 * Payment, sending and cancelling never share a column (plan section 8).
 * Sending is recorded per item and as shipments, of which an order may
 * have several (D-176); refunds are rows of their own (D-175).
 *
 * The studio's order screens need a permission of their own; the roles are
 * brought up to date here so that a deploy needs no extra step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            // What people say to each other: "4827-1936". Random, so it
            // tells nobody how many orders there have been.
            $table->string('number', 12)->unique();
            // The secret in the address of the buyer's own page.
            $table->string('public_token', 64)->collation('utf8mb4_bin')->unique();
            // Of the form that made it: sent twice, it finds the same order.
            $table->uuid('submission_key')->unique();
            $table->string('origin', 20);
            $table->foreignId('quote_id')->nullable()->constrained('quotes')->restrictOnDelete();

            $table->string('name', 100)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('shipping_name', 100)->nullable();
            $table->string('shipping_line1')->nullable();
            $table->string('shipping_line2')->nullable();
            $table->string('shipping_city', 100)->nullable();
            $table->string('shipping_state', 100)->nullable();
            $table->string('shipping_postal_code', 20)->nullable();
            $table->char('shipping_country', 2)->nullable();
            $table->timestamp('buyer_details_removed_at')->nullable();

            $table->unsignedInteger('subtotal_cents');
            $table->unsignedInteger('shipping_cents');
            // Zero until the gateway says what it charged (plan section 6, "Tax").
            $table->unsignedInteger('tax_cents')->default(0);
            $table->unsignedInteger('total_cents');
            $table->char('currency', 3)->default('USD');

            $table->string('payment_state', 20)->default('waiting');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('not_completed_at')->nullable();
            $table->timestamp('refunded_at')->nullable();

            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();

            // Why it needs a person, what happened and what the site did,
            // and afterwards what was done about it.
            $table->string('attention_reason', 40)->nullable();
            $table->text('attention_note')->nullable();
            $table->timestamp('attention_at')->nullable();
            $table->text('attention_resolution')->nullable();
            $table->timestamp('attention_resolved_at')->nullable();
            $table->foreignId('attention_resolved_by')->nullable()->constrained('users')->nullOnDelete();

            $table->text('studio_note')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('live_quote_id')->nullable()
                ->storedAs("if(payment_state = 'not_completed', null, quote_id)");
            $table->unique('live_quote_id');

            $table->index(['payment_state', 'created_at']);
            $table->index(['attention_at', 'attention_resolved_at']);
            $table->index('created_at');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('kind', 20);

            $table->foreignId('artwork_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('print_option_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('series_id')->nullable()->constrained('series')->nullOnDelete();
            $table->foreignId('series_style_id')->nullable()->constrained('series_styles')->nullOnDelete();
            // For a print: the photograph it reproduces. The row's number,
            // and the SHA-256 of its preserved source, which says exactly
            // which picture it was whatever happens to the row (D-176).
            $table->foreignId('photograph_id')->nullable()->constrained()->nullOnDelete();
            $table->char('photograph_checksum', 64)->nullable();

            $table->string('title');
            $table->text('description')->nullable();
            $table->json('options')->nullable();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedInteger('unit_price_cents');
            // Typed by the buyer on a made-to-order item: plain text (D-174).
            $table->text('customer_note')->nullable();

            $table->string('sending_state', 20)->default('not_yet');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->foreignId('declined_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['order_id', 'position']);
            $table->index('sending_state');
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('artwork_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('print_option_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('state', 20)->default('held');
            // When it is time to close the payment page. Its passing proves
            // nothing about the payment and releases nothing by itself.
            $table->dateTime('close_after');
            $table->timestamp('taken_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('live_artwork_id')->nullable()
                ->storedAs("if(state in ('held', 'taken'), artwork_id, null)");
            $table->unique('live_artwork_id');

            $table->index(['state', 'close_after']);
            $table->index(['print_option_id', 'state']);
        });

        DB::statement('ALTER TABLE reservations ADD CONSTRAINT reservations_one_thing CHECK ((artwork_id IS NULL) <> (print_option_id IS NULL))');
        DB::statement('ALTER TABLE reservations ADD CONSTRAINT reservations_quantity CHECK (quantity >= 1 AND (artwork_id IS NULL OR quantity = 1))');

        Schema::create('checkouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('gateway', 20);
            // Made and stored before the gateway is asked for anything.
            $table->string('idempotency_key', 64)->collation('utf8mb4_bin')->unique();
            $table->string('gateway_reference', 191)->nullable()->collation('utf8mb4_bin')->unique();
            $table->text('page_url')->nullable();
            $table->string('state', 20)->default('starting');
            // When the payment page was asked to close.
            $table->dateTime('closes_at');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            // The last time the gateway was asked about it, by anyone.
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('live_order_id')->nullable()
                ->storedAs("if(state in ('starting', 'open', 'paid'), order_id, null)");
            $table->unique('live_order_id');

            $table->index(['state', 'closes_at']);
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20);
            $table->string('event_id', 191)->collation('utf8mb4_bin');
            $table->string('kind', 40);
            // The checkout it is about, by the gateway's reference.
            $table->string('reference', 191)->nullable()->collation('utf8mb4_bin');
            // The facts it stated, without the buyer's name, email or address.
            $table->json('payload');
            $table->dateTime('received_at');
            // A message is finished only when this is set, in the same
            // transaction as its effects.
            $table->timestamp('applied_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();

            $table->unique(['gateway', 'event_id']);
            $table->index(['applied_at', 'received_at']);
            $table->index('reference');
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('USD');
            $table->string('gateway', 20);
            // NULL only for a refund the studio is about to ask for (D-175).
            $table->string('gateway_reference', 191)->nullable()->collation('utf8mb4_bin')->unique();
            $table->string('idempotency_key', 64)->nullable()->collation('utf8mb4_bin')->unique();
            $table->string('state', 20);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'state']);
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('sender', 20)->default('studio');
            // Room for a print provider (D-176); none is chosen.
            $table->string('provider', 40)->nullable();
            $table->string('provider_reference', 191)->nullable();
            $table->string('carrier', 60)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->string('status', 20);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['provider', 'provider_reference']);
        });

        Schema::create('order_item_shipment', function (Blueprint $table) {
            $table->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);

            $table->primary(['shipment_id', 'order_item_id']);
        });

        StudioRoles::sync();
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100300_create_order_tables');

        Schema::dropIfExists('order_item_shipment');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('checkouts');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
