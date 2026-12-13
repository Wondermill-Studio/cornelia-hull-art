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
     * The same visitor, or someone at the same network address, held this
     * original a moment ago and let it go unpaid: it may not be held from
     * there again until a short while has passed
     * (`shop.holds.cooldown_minutes`), so that it can be bought by others.
     */
    case HeldRecently = 'held_recently';

    // Made to order (work package 6). Nothing is held for such a line;
    // these say what changed about its series since the cart was filled.

    /** The series is no longer bought directly: Cornelia now agrees each piece before it is paid for. */
    case NeedsApproval = 'needs_approval';

    /** The style chosen is no longer offered, or the series now has styles and none was chosen. */
    case StyleUnavailable = 'style_unavailable';

    /** The buyer's note does not pass the check it passed, or never took, before (D-174). */
    case NoteRefused = 'note_refused';

    /** The series no longer takes a note, and the line has one. */
    case NoteNotOffered = 'note_not_offered';

    // From a quote (work package 7).

    /**
     * The quote is not open to be paid: it was withdrawn or replaced, is
     * being withdrawn, has run out, or was paid already.
     */
    case QuoteClosed = 'quote_closed';
}
