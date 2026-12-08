<?php

namespace App\Shop\Requests;

use App\Models\Quote;

/**
 * What came of "Send to the buyer" (App\Shop\Requests\Quotes::send()).
 */
final readonly class Sending
{
    public const SENT = 'sent';

    /** Sent a moment ago by another press or another person: nothing was written or emailed again. */
    public const ALREADY_SENT = 'already_sent';

    /** The draft is not finished (QuoteDraft::missing()). */
    public const NOT_READY = 'not_ready';

    /** The shop is off or cannot take payment: the buyer could not pay. */
    public const SHOP_OFF = 'shop_off';

    /** The request is declined or closed. */
    public const REQUEST_OVER = 'request_over';

    /** The quote this would replace could not be withdrawn: see `earlier`. */
    public const EARLIER_IN_THE_WAY = 'earlier_in_the_way';

    /**
     * @param  self::*  $status
     * @param  string|null  $token  The invitation's token, the one time it can be had: for the email, and for the studio to copy when the email is withheld.
     * @param  string|null  $email  What became of the invitation email (OrderEmails::SENT and the rest).
     * @param  Withdrawal|null  $earlier  Why the earlier quote is in the way.
     * @param  bool  $replaced  Whether an earlier quote gave way to this one.
     */
    public function __construct(
        public string $status,
        public ?Quote $quote = null,
        public ?string $token = null,
        public ?string $email = null,
        public ?Withdrawal $earlier = null,
        public bool $replaced = false,
    ) {}
}
