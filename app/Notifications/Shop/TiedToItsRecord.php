<?php

namespace App\Notifications\Shop;

/**
 * An email of the shop's that knows which row says what became of it
 * (`order_emails` or `request_emails`, by its marker), so that it can say
 * there when it could not be sent after all (KeepsTrying).
 */
interface TiedToItsRecord
{
    public const ORDER = 'order';

    public const REQUEST = 'request';

    /**
     * @param  self::ORDER|self::REQUEST  $of  Whose email it is: an order's or a request's.
     * @param  string  $marker  The marker of its row.
     */
    public function follows(string $of, string $marker): void;
}
