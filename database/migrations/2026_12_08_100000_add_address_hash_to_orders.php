<?php

use App\Shop\CommerceRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * After the independent review of Phase 5 (M1): the limits on holding
 * without paying were counted by "visitor" alone, which is a name kept in
 * her session, so a visitor who threw her cookie away escaped them.
 *
 * `orders.address_hash` names the network address an order was started
 * from, so that the wait and the most unpaid orders can also be counted by
 * address. It is a keyed HMAC (SHA-256 with the application's key,
 * App\Shop\Checkout\StartCheckout::addressHash()): the address itself is
 * never stored, and without the key the column cannot be turned back into
 * addresses by hashing every address there is. Null for an order that
 * gives none (a quote's) and wherever counting by address is switched off
 * (`shop.holds.by_address`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->char('address_hash', 64)->nullable()->after('source_hash');
            $table->index(['address_hash', 'payment_state']);
        });
    }

    public function down(): void
    {
        CommerceRecords::refuseToLoseThem('2026_12_08_100000_add_address_hash_to_orders');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['address_hash', 'payment_state']);
            $table->dropColumn('address_hash');
        });
    }
};
