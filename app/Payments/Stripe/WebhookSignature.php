<?php

namespace App\Payments\Stripe;

use SensitiveParameter;

/**
 * Checks the `Stripe-Signature` header of a message against its exact
 * bytes, as Stripe documents doing it by hand
 * (https://docs.stripe.com/webhooks, "Verify webhook signatures manually",
 * read 8 December 2026):
 *
 * 1. The header is entries separated by commas, each `name=value`. `t` is
 *    the time Stripe signed at; each `v1` is a signature. "It might appear
 *    multiple times": while a signing secret is being rolled Stripe sends
 *    one `v1` per active secret. Every other entry is ignored: `v0` ("your
 *    code must ignore entries of this type"), and `secret`, `destination`
 *    and `payload`, which are unsigned notes for debugging ("your
 *    integration must accept unknown entries and must not depend on a
 *    fixed entry count or order").
 * 2. The signed text is the time, a full stop, and the body exactly as
 *    received.
 * 3. The expected signature is HMAC-SHA256 of that text with a signing
 *    secret as the key, in hexadecimal.
 * 4. Compared in constant time with every `v1`; one match is enough. The
 *    message is then refused if its time is further from now than the
 *    tolerance, which is never zero ("a tolerance value of 0 disables the
 *    recency check entirely"). Stripe's own libraries allow five minutes.
 *
 * The site may know two secrets, the current one and the one before it,
 * so that a secret can be rolled without a message being refused in
 * between: Stripe keeps the old one active for up to 7 days.
 *
 * A message sent again by Stripe is signed again with a new time, so the
 * tolerance does not stand in the way of its retries; the same bytes and
 * header posted again by somebody else are refused once they are older
 * than the tolerance, and until then are the same message with the same
 * identifier, which is applied once (App\Models\PaymentEvent).
 */
final class WebhookSignature
{
    public const HEADER = 'Stripe-Signature';

    /**
     * @param  list<string>  $secrets
     */
    public static function holds(string $body, ?string $header, #[SensitiveParameter] array $secrets, int $toleranceSeconds, int $now): bool
    {
        if ($header === null || $header === '' || strlen($header) > 4096 || $secrets === [] || $toleranceSeconds < 1) {
            return false;
        }

        $time = null;
        $signatures = [];

        foreach (explode(',', $header) as $entry) {
            $pair = explode('=', trim($entry), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't') {
                // One time, in digits. A header with two is not Stripe's.
                if ($time !== null || preg_match('/\A\d{1,12}\z/', $pair[1]) !== 1) {
                    return false;
                }

                $time = $pair[1];
            }

            if ($pair[0] === 'v1' && preg_match('/\A[0-9a-f]{64}\z/', $pair[1]) === 1) {
                $signatures[] = $pair[1];
            }
        }

        if ($time === null || $signatures === [] || count($signatures) > 8) {
            return false;
        }

        $matched = false;

        foreach ($secrets as $secret) {
            if ($secret === '') {
                continue;
            }

            $expected = hash_hmac('sha256', $time.'.'.$body, $secret);

            foreach ($signatures as $given) {
                // No early exit: every pair is compared, whichever matches.
                $matched = hash_equals($expected, $given) || $matched;
            }
        }

        return $matched && abs($now - (int) $time) <= $toleranceSeconds;
    }

    /** A header for a body, as Stripe would sign it. For tests and nothing else. */
    public static function sign(string $body, #[SensitiveParameter] string $secret, int $at): string
    {
        return 't='.$at.',v1='.hash_hmac('sha256', $at.'.'.$body, $secret);
    }
}
