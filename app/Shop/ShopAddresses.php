<?php

namespace App\Shop;

use App\Models\Order;

/**
 * The addresses the shop gives to the payment gateway: where a buyer comes
 * back to after paying, and where she comes back to if she leaves the
 * payment page without paying.
 *
 * They are built from the configured APP_URL and nothing else, never from
 * the request that happens to be running: a payment page is asked for
 * again with exactly the same request when its answer was lost (plan
 * section 5), by her retry or by the scheduled run, which has no request
 * at all. An address that followed the Host header would make that second
 * request a different one.
 *
 * The public pages themselves are work package 4, which serves these two
 * paths; both first parts are reserved (App\Support\ReservedPaths).
 */
final class ShopAddresses
{
    public const ORDER_PATH = 'order';

    public const CART_PATH = 'cart';

    /** The buyer's own page for her order, which cannot be guessed. */
    public static function order(Order $order): string
    {
        return self::root().'/'.self::ORDER_PATH.'/'.$order->public_token;
    }

    public static function cart(): string
    {
        return self::root().'/'.self::CART_PATH;
    }

    private static function root(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
