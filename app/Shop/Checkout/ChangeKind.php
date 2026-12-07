<?php

namespace App\Shop\Checkout;

/**
 * What can have changed between a cart being filled and its checkout
 * starting (plan section 4, step 3). Wording for the visitor is the public
 * pages' (work package 4); these only say which thing happened.
 */
enum ChangeKind: string
{
    /** The shop was turned off. */
    case ShopClosed = 'shop_closed';

    /** The piece or print size is no longer offered: off the site, not for sale, removed. */
    case Unavailable = 'unavailable';

    /** Someone else is paying for the original at this moment. */
    case BeingBought = 'being_bought';

    /** The original was sold. */
    case Sold = 'sold';

    /** None of the print size is left. */
    case SoldOut = 'sold_out';

    /** Fewer of the print size are left than were asked for. */
    case FewerLeft = 'fewer_left';

    case PriceChanged = 'price_changed';

    case ShippingChanged = 'shipping_changed';

    /**
     * The same visitor held this original a moment ago and let it go
     * unpaid: she may not hold it again until a short while has passed
     * (`shop.holds.cooldown_minutes`), so that it can be bought by others.
     */
    case HeldRecently = 'held_recently';
}
