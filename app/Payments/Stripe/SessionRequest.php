<?php

namespace App\Payments\Stripe;

use App\Payments\CheckoutRequest;
use App\Payments\TaxStrategy;

/**
 * What the shop's request for a payment page becomes when it is put to
 * Stripe: the parameters of "Create a Checkout Session"
 * (https://docs.stripe.com/api/checkout/sessions/create, read 8 December
 * 2026, API version 2026-11-18.endive), as an ordered list of pairs, so
 * that the same request always makes the same bytes.
 *
 * | Sent | Why, from the page above unless another is named |
 * | --- | --- |
 * | `mode=payment`, `ui_mode=hosted_page` | One payment, on Stripe's own page |
 * | `client_reference_id`, `metadata[order]`, `metadata[checkout]` | "can be used to reconcile the Session with your internal systems" (at most 200 characters). The order's number, and a fingerprint of the checkout's idempotency key: how a page is found again when the key itself has been forgotten |
 * | `payment_intent_data[metadata]`, `[description]` | The same on the payment, which is what a refund or a dispute names, and what is seen in the dashboard |
 * | `success_url`, `cancel_url` | The buyer's own order page, or her cart |
 * | `expires_at` | "anywhere from 30 minutes to 24 hours after Checkout Session creation" |
 * | `customer_email` | "Use this parameter to prefill customer data if you already have an email on file" (a quote's buyer) |
 * | `allowed_payment_method_types` | "Only payment methods that are both dynamically eligible and present in this list will be offered". `card` by default: cards, and with them the wallets that pay by card at once (D-164: nothing that settles later). The older `payment_method_types` is no longer a parameter in this version |
 * | `adaptive_pricing[enabled]=false` | Otherwise it "defaults to your dashboard setting", and a buyer could be shown and charged another currency than the order's |
 * | `line_items[n][price_data]…` | The order's own lines, each with its own name and price: nothing is kept in Stripe's catalogue. At most 100 lines |
 * | `shipping_address_collection[allowed_countries]` | The one country the shop sends to |
 * | `shipping_options[0][shipping_rate_data]` | The flat rate, as a fixed amount: always sent, even when it is nothing, so that the shipping is always stated apart from the lines |
 * | `automatic_tax[enabled]` | `true` only where the site's tax strategy is "gateway" (https://docs.stripe.com/tax/checkout/page); then every price and the shipping are marked `tax_behavior=exclusive`, so that the amount before tax stays the order's |
 *
 * Not sent, on purpose: `customer_creation` (no customer is kept),
 * `payment_intent_data[receipt_email]` (whether Stripe emails receipts is
 * a setting of the account), `statement_descriptor` or its suffix (the
 * account's; not decided, D-168), `after_expiration[recovery]` (a second
 * page for an order must never be made behind the site's back),
 * `allow_promotion_codes`, `invoice_creation`.
 */
final class SessionRequest
{
    /** Stripe's tax code for shipping (the page above, `shipping_rate_data.tax_code`). */
    public const SHIPPING_TAX_CODE = 'txcd_92010001';

    /** The shortest and longest a page may be asked to stay open, in seconds from its making. */
    public const MINIMUM_SECONDS = 1800;

    public const MAXIMUM_SECONDS = 86400;

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function pairs(CheckoutRequest $request, StripeConfig $config): array
    {
        $currency = strtolower($request->currency);
        $taxed = $request->tax === TaxStrategy::Gateway;
        $mark = self::fingerprint($request->idempotencyKey);

        // As they were when the request was first made, if it says
        // (CheckoutRequest::$options): a repeat is the same bytes.
        $methods = is_array($request->options['payment_methods'] ?? null) && $request->options['payment_methods'] !== []
            ? array_values(array_filter($request->options['payment_methods'], is_string(...)))
            : $config->paymentMethods;
        $taxCode = array_key_exists('tax_code', $request->options)
            ? (is_string($request->options['tax_code']) && $request->options['tax_code'] !== '' ? $request->options['tax_code'] : null)
            : $config->taxCode;

        $pairs = [
            ['mode', 'payment'],
            ['ui_mode', 'hosted_page'],
            ['client_reference_id', $request->orderReference],
            ['metadata[order]', $request->orderReference],
            ['metadata[checkout]', $mark],
            ['success_url', $request->successUrl],
            ['cancel_url', $request->cancelUrl],
            ['expires_at', (string) $request->closesAt->getTimestamp()],
            ['submit_type', 'pay'],
            ['adaptive_pricing[enabled]', 'false'],
            ['automatic_tax[enabled]', $taxed ? 'true' : 'false'],
        ];

        if ($request->customerEmail !== null && $request->customerEmail !== '') {
            $pairs[] = ['customer_email', $request->customerEmail];
        }

        foreach ($methods as $number => $method) {
            $pairs[] = ['allowed_payment_method_types['.$number.']', $method];
        }

        foreach ($request->lines as $number => $line) {
            $at = 'line_items['.$number.']';
            $pairs[] = [$at.'[quantity]', (string) $line->quantity];
            $pairs[] = [$at.'[price_data][currency]', $currency];
            $pairs[] = [$at.'[price_data][unit_amount]', (string) $line->unitPriceCents];
            $pairs[] = [$at.'[price_data][product_data][name]', $line->title];

            if ($line->description !== null && trim($line->description) !== '') {
                $pairs[] = [$at.'[price_data][product_data][description]', $line->description];
            }

            if ($taxed) {
                $pairs[] = [$at.'[price_data][tax_behavior]', 'exclusive'];

                if ($taxCode !== null) {
                    $pairs[] = [$at.'[price_data][product_data][tax_code]', $taxCode];
                }
            }
        }

        $pairs[] = ['shipping_address_collection[allowed_countries][0]', strtoupper($request->allowedCountry)];
        $pairs[] = ['shipping_options[0][shipping_rate_data][type]', 'fixed_amount'];
        $pairs[] = ['shipping_options[0][shipping_rate_data][display_name]', 'Shipping'];
        $pairs[] = ['shipping_options[0][shipping_rate_data][fixed_amount][amount]', (string) $request->shippingCents];
        $pairs[] = ['shipping_options[0][shipping_rate_data][fixed_amount][currency]', $currency];

        if ($taxed) {
            $pairs[] = ['shipping_options[0][shipping_rate_data][tax_behavior]', 'exclusive'];
            $pairs[] = ['shipping_options[0][shipping_rate_data][tax_code]', self::SHIPPING_TAX_CODE];
        }

        $pairs[] = ['payment_intent_data[description]', 'Order '.$request->orderReference];
        $pairs[] = ['payment_intent_data[metadata][order]', $request->orderReference];
        $pairs[] = ['payment_intent_data[metadata][checkout]', $mark];

        return $pairs;
    }

    /**
     * What a page carries of its checkout's idempotency key: enough to
     * know the page again, and not the key itself, which is what lets a
     * request be repeated.
     */
    public static function fingerprint(string $idempotencyKey): string
    {
        return substr(hash('sha256', 'checkout|'.$idempotencyKey), 0, 32);
    }
}
