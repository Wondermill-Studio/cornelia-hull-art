<?php

namespace App\Payments\Stripe;

/**
 * Takes out of a piece of text everything that must not reach a log, an
 * exception or a screen: Stripe's keys and signing secrets, the address of
 * a payment page (whoever has it can pay on it), any other web address,
 * and email addresses (a buyer's). What Stripe says about a refused
 * request can quote what it was sent, so its words go through here before
 * they go anywhere.
 */
final class Redact
{
    /** How much of Stripe's own sentence is kept, at most. */
    private const LENGTH = 300;

    public static function text(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $text = (string) preg_replace([
            // sk_test_…, sk_live_…, rk_test_…, rk_live_…, pk_…, whsec_…
            '/\b(?:sk|rk|pk)_(?:test|live)_[A-Za-z0-9_*.]+/',
            '/\bwhsec_[A-Za-z0-9_+\/=]+/',
            '#\bhttps?://[^\s"\'<>]+#i',
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
            '/[\x00-\x1F\x7F]+/',
        ], ['[key]', '[secret]', '[address]', '[email]', ' '], $text);

        return mb_strlen($text) > self::LENGTH ? mb_substr($text, 0, self::LENGTH).'…' : $text;
    }

    /**
     * Stripe's identifiers are safe to log, apart from the secrets above:
     * this keeps one only if it looks like one (`cs_test_…`, `pi_…`,
     * `req_…`), so that nothing else can ride in its place.
     */
    public static function id(mixed $id): ?string
    {
        return is_string($id) && preg_match('/\A[a-z]{2,6}_[A-Za-z0-9_]{1,120}\z/', $id) === 1
            && preg_match('/\A(?:sk|rk|pk|whsec)_/', $id) !== 1 ? $id : null;
    }
}
