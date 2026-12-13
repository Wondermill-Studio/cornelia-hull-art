<?php

namespace App\Shop;

use RuntimeException;
use Throwable;

/**
 * A change in the shop could not be made just now because others were
 * changing the same rows: the database chose this one to give way (a
 * deadlock), or it waited too long for a lock, and trying again a few
 * times did not help. Nothing was written. Whoever asked says "try
 * again": a buyer is asked to press once more, a message is sent again,
 * the reconciliation run comes back in a minute.
 */
final class ShopBusy extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The shop could not make a change just now; nothing was written. It can be tried again.', 0, $previous);
    }
}
