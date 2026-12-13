<?php

namespace App\Shop\Checkout;

use RuntimeException;

/**
 * The database's own rule refused a second hold on an original (the unique
 * index on `reservations.live_artwork_id`): the last guard, reached only
 * if the check under the piece's lock was somehow passed. Thrown inside
 * the transaction that was writing the order, so that all of it is undone.
 *
 * @internal
 */
final class HeldBySomeoneElse extends RuntimeException
{
    public function __construct(public readonly int $position, public readonly int $artworkId)
    {
        parent::__construct('The original is held for another order.');
    }
}
