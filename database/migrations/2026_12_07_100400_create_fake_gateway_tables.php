<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * FAKE. The memory of the fake payment gateway (App\Payments\Fake): the
 * payment pages it "made", the refunds and messages it "sent", and what
 * tests told it to do wrong. Nothing here is an order or a payment; no
 * shop code reads these tables, only the fake gateway does, through the
 * same interface as the real one.
 *
 * In the database, not in memory, so that the browser tests and the
 * processes of one instance (web, queue, scheduler) see the same gateway.
 * The tables exist everywhere, so that every database has one shape; in
 * production they stay empty, because the fake gateway refuses to exist
 * there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fake_gateway_checkouts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 64)->collation('utf8mb4_bin')->unique();
            $table->string('idempotency_key', 64)->collation('utf8mb4_bin')->unique();
            // What was asked for, to tell a repeated request from a different one.
            $table->char('request_hash', 64);
            $table->string('order_reference', 64);
            $table->json('lines');
            $table->unsignedInteger('subtotal_cents');
            $table->unsignedInteger('shipping_cents');
            $table->unsignedInteger('tax_cents')->default(0);
            $table->unsignedInteger('total_cents');
            $table->char('currency', 3);
            $table->char('allowed_country', 2);
            // Asked to work the tax out on its own page.
            $table->boolean('tax_by_gateway')->default(false);
            $table->string('status', 20)->default('open');
            $table->boolean('paid')->default(false);
            // A made-up buyer, as the page would have collected.
            $table->json('customer')->nullable();
            // What it has been told to state wrongly, if anything.
            $table->json('misstated')->nullable();
            $table->dateTime('closes_at');
            $table->text('url');
            $table->text('success_url');
            $table->text('cancel_url');
            $table->timestamps();
        });

        Schema::create('fake_gateway_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fake_gateway_checkout_id')->constrained('fake_gateway_checkouts')->cascadeOnDelete();
            $table->string('reference', 64)->collation('utf8mb4_bin')->unique();
            $table->unsignedInteger('amount_cents');
            $table->string('status', 20);
            $table->timestamps();
        });

        Schema::create('fake_gateway_messages', function (Blueprint $table) {
            $table->id();
            // Not unique here on purpose: the receiving side must cope.
            $table->string('event_id', 64)->index();
            $table->string('kind', 40);
            $table->foreignId('fake_gateway_checkout_id')->nullable()->constrained('fake_gateway_checkouts')->cascadeOnDelete();
            // Exactly the bytes that are signed and sent.
            $table->longText('body');
            $table->unsignedInteger('deliveries')->default(0);
            $table->timestamps();
        });

        Schema::create('fake_gateway_scripts', function (Blueprint $table) {
            $table->id();
            // open, facts or close.
            $table->string('operation', 20);
            $table->string('behaviour', 40);
            // How many more times; NULL for every time.
            $table->unsignedInteger('remaining')->nullable();
            $table->timestamps();

            $table->index(['operation', 'id']);
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100400_create_fake_gateway_tables');

        Schema::dropIfExists('fake_gateway_scripts');
        Schema::dropIfExists('fake_gateway_messages');
        Schema::dropIfExists('fake_gateway_refunds');
        Schema::dropIfExists('fake_gateway_checkouts');
    }
};
