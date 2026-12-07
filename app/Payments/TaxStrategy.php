<?php

namespace App\Payments;

/**
 * Who works out the tax of an order (plan section 6, "Tax"). A setting
 * (config/shop.php), not code, and not yet a decision: what tax is owed is
 * the owner's to settle (D-168).
 *
 * - none: the page charges the lines and the shipping and nothing more.
 * - gateway: the provider works the tax out on its own page from the
 *   buyer's address; the site records what it charged, and still checks
 *   the amount before tax and the shipping itself.
 */
enum TaxStrategy: string
{
    case None = 'none';
    case Gateway = 'gateway';
}
