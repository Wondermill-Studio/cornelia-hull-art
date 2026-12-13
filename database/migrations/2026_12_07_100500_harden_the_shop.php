<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What an independent review of the shop's first two work packages found
 * that the tables themselves had to answer for.
 *
 * - `reservations`: the foreign key to a print size used the index
 *   (print_option_id, state). Changing a hold's state rewrote its entry in
 *   that index, the database checked the key again, and so took a lock on
 *   the print size's row: paying locked size then piece, a checkout piece
 *   then size, and one of them was killed (a deadlock). The key now has a
 *   plain index of its own, which a change of state does not touch.
 * - `payment_events.attempts` could hold 65,535 and no more; adding one to
 *   that was an error that stopped every reconciliation run. It is wider,
 *   and the application stops counting long before it is full.
 *   `next_attempt_at` is when a message that keeps failing is tried next:
 *   less and less often. `payment_reference` is the payment a message
 *   names when it names no checkout (a refund's does).
 * - `checkouts.request` is the request for a payment page exactly as it
 *   was first made, so that asking again asks the same thing whatever has
 *   changed in the site's settings since. `payment_reference` is the
 *   gateway's name for the payment itself, known once paid.
 *   `failure_code` replaces `failure_reason`: a code of the site's own,
 *   never the gateway's words. `ended_*` say who ended a checkout that
 *   was never offered to its buyer, when and why.
 * - `orders.source_hash` names, without saying who, the visitor an order
 *   came from, so that one visitor cannot hold everything at once.
 * - `order_announcements`: what is to be told about an order (it was
 *   paid, it was not completed, it was refunded, it needs attention),
 *   written in the same transaction as the change itself and delivered
 *   afterwards, so that a process that stops in between loses nothing.
 * - The fake gateway learns a payment's own reference and a dispute.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The new index first: the foreign key must have one at every moment.
        Schema::table('reservations', function (Blueprint $table) {
            $table->index('print_option_id');
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['print_option_id', 'state']);
        });

        Schema::table('payment_events', function (Blueprint $table) {
            $table->unsignedInteger('attempts')->default(0)->change();
            $table->dateTime('next_attempt_at')->nullable()->after('attempts');
            $table->string('payment_reference', 191)->nullable()->collation('utf8mb4_bin')->after('reference');
            $table->index('payment_reference');
        });

        Schema::table('checkouts', function (Blueprint $table) {
            $table->string('payment_reference', 191)->nullable()->collation('utf8mb4_bin')->after('gateway_reference');
            $table->unique('payment_reference');
            $table->json('request')->nullable()->after('page_url');
            $table->string('failure_code', 40)->nullable()->after('failed_at');
            $table->timestamp('ended_at')->nullable()->after('failure_code');
            $table->foreignId('ended_by')->nullable()->after('ended_at')->constrained('users')->nullOnDelete();
            $table->string('ended_why', 500)->nullable()->after('ended_by');
            $table->dropColumn('failure_reason');
        });

        Schema::table('orders', function (Blueprint $table) {
            // An HMAC of whatever named the visitor; never the name itself.
            $table->char('source_hash', 64)->nullable()->after('quote_id');
            $table->index(['source_hash', 'payment_state']);
        });

        Schema::create('order_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('kind', 40);
            // What kind alone does not say: the reason for attention,
            // whether a refund was of everything. Never a buyer's details.
            $table->json('detail')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            // Not before this: set ahead by whoever takes it up, so that
            // two do not deliver it at once and a failure waits its turn.
            $table->dateTime('retry_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('created_at');

            $table->index(['delivered_at', 'retry_at']);
        });

        Schema::table('fake_gateway_checkouts', function (Blueprint $table) {
            $table->string('payment_reference', 64)->nullable()->collation('utf8mb4_bin')->after('reference');
            $table->unique('payment_reference');
            $table->boolean('disputed')->default(false)->after('paid');
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_07_100500_harden_the_shop');

        Schema::table('fake_gateway_checkouts', function (Blueprint $table) {
            $table->dropUnique(['payment_reference']);
            $table->dropColumn(['payment_reference', 'disputed']);
        });

        Schema::dropIfExists('order_announcements');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['source_hash', 'payment_state']);
            $table->dropColumn('source_hash');
        });

        Schema::table('checkouts', function (Blueprint $table) {
            $table->dropUnique(['payment_reference']);
            $table->dropConstrainedForeignId('ended_by');
            $table->dropColumn(['payment_reference', 'request', 'failure_code', 'ended_at', 'ended_why']);
            $table->string('failure_reason', 500)->nullable()->after('failed_at');
        });

        // What the narrower column cannot hold, it would refuse.
        DB::table('payment_events')->where('attempts', '>', 65535)->update(['attempts' => 65535]);

        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropIndex(['payment_reference']);
            $table->dropColumn(['payment_reference', 'next_attempt_at']);
            $table->unsignedSmallInteger('attempts')->default(0)->change();
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->index(['print_option_id', 'state']);
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['print_option_id']);
        });
    }
};
