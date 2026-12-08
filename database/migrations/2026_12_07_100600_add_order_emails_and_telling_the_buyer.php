<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work package 5 of Phase 5: orders in the studio and their emails.
 *
 * - `order_emails`: one row for each email about an order that the site
 *   set out to send, written before the email is handed to the queue and
 *   in the same transaction. `marker` is unique and names what the email
 *   follows (an announcement's number, a shipment's), so an announcement
 *   delivered twice, or by two workers at once, sends one email. The row
 *   also says what became of it, which the order's history shows: handed
 *   over, withheld on a test site, held back by the day's limit, or not
 *   sent for want of an address. It holds no address and no name.
 * - `shipments.buyer_told_at`: when the buyer was emailed that this
 *   parcel was sent, if she was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('recipient', 10);
            $table->string('marker', 100)->unique();
            $table->string('outcome', 20);
            $table->dateTime('created_at');

            $table->index(['order_id', 'created_at']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('buyer_told_at')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100600_add_order_emails_and_telling_the_buyer');

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('buyer_told_at');
        });

        Schema::dropIfExists('order_emails');
    }
};
