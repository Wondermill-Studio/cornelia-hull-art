<?php

namespace App\Shop\Checkout;

/**
 * What came of asking the gateway for a checkout's payment page.
 */
enum Opening: string
{
    /** The page exists and its reference is recorded: the checkout is open (or was opened by someone else meanwhile). */
    case Opened = 'opened';

    /** The gateway refused outright. No page exists; the checkout failed and what the order held was given up. */
    case Refused = 'refused';

    /** No answer that can be trusted. A page may exist: everything is kept, to be asked again with the same key. */
    case Unknown = 'unknown';
}
