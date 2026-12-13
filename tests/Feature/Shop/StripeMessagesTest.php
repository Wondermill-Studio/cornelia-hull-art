<?php

namespace Tests\Feature\Shop;

use App\Payments\Exceptions\MessageRefused;
use App\Payments\GatewayEventKind;
use App\Payments\PaymentGateway;
use App\Payments\Stripe\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\Exception\SignatureVerificationException;
use Stripe\WebhookSignature as StripesOwn;
use Tests\Support\Shop\FakeStripe;
use Tests\TestCase;

/**
 * Stripe's messages: the signature (https://docs.stripe.com/webhooks,
 * "Verify webhook signatures manually", read 8 December 2026) and what is
 * read from a message once it is believed. Signatures here are worked out
 * by the test itself and, where it says so, checked against Stripe's own
 * PHP library, which is in the project for exactly that and is never
 * called by the site. No message here came from Stripe.
 */
class StripeMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = '{"id":"evt_test_FAKE0001","object":"event","api_version":"2026-11-18.endive","created":1796637600,"data":{"object":{"id":"cs_test_FAKE0001","object":"checkout.session","payment_intent":"pi_test_FAKE0001"}},"livemode":false,"type":"checkout.session.completed"}';

    private FakeStripe $stripe;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));
        $this->now = now()->getTimestamp();
        config(['shop.gateway' => null, 'shop.stripe.secret' => FakeStripe::KEY, 'shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET]);
        $this->stripe = FakeStripe::install();
    }

    private function gateway(): PaymentGateway
    {
        return app(PaymentGateway::class);
    }

    private function sign(string $body, string $secret = FakeStripe::WEBHOOK_SECRET, ?int $at = null): string
    {
        return FakeStripe::signature($body, $secret, $at ?? $this->now);
    }

    private function assertRefused(string $body, ?string $signature, string $what): void
    {
        try {
            $this->gateway()->readMessage($body, $signature);
            $this->fail($what.' should have been refused.');
        } catch (MessageRefused $refused) {
            $this->assertStringNotContainsString('whsec_', $refused->getMessage());
        }
    }

    public function test_a_message_signed_with_the_sites_secret_is_believed(): void
    {
        $event = $this->gateway()->readMessage(self::BODY, $this->sign(self::BODY));

        $this->assertSame(['evt_test_FAKE0001', GatewayEventKind::CheckoutCompleted, 'cs_test_FAKE0001', 1796637600], [$event->id, $event->kind, $event->reference, $event->occurredAt->getTimestamp()]);
    }

    public function test_the_sites_reckoning_of_a_signature_is_stripes_own(): void
    {
        foreach ([self::BODY, '{}', "{\"a\":\"line\\nbreak \u{00e9} \u{1F600}\"}  \n", ''] as $body) {
            $header = WebhookSignature::sign($body, FakeStripe::WEBHOOK_SECRET, $this->now);

            $this->assertSame($this->sign($body), $header);
            // Stripe's library, with its check of the time left out: the clock here is the test's.
            $this->assertTrue(StripesOwn::verifyHeader($body, $header, FakeStripe::WEBHOOK_SECRET));
            $this->assertTrue(WebhookSignature::holds($body, $header, [FakeStripe::WEBHOOK_SECRET], 300, $this->now));

            foreach ([[$body.' ', $header], [$body, $this->sign($body, 'whsec_NOTTHESECRET')]] as [$bytes, $signature]) {
                $this->assertFalse(WebhookSignature::holds($bytes, $signature, [FakeStripe::WEBHOOK_SECRET], 300, $this->now));

                try {
                    StripesOwn::verifyHeader($bytes, $signature, FakeStripe::WEBHOOK_SECRET);
                    $this->fail('Stripe\'s own library accepts what the site refuses.');
                } catch (SignatureVerificationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_a_wrong_missing_or_malformed_signature_is_refused(): void
    {
        $good = $this->sign(self::BODY);
        $mac = substr($good, strpos($good, 'v1=') + 3);

        foreach ([
            'no header' => null,
            'an empty header' => '',
            'another secret' => $this->sign(self::BODY, 'whsec_NOTTHESECRET'),
            'the signature of other bytes' => $this->sign(self::BODY.' '),
            'no time' => 'v1='.$mac,
            'no signature' => 't='.$this->now,
            'a time that is not a number' => 't=now,v1='.$mac,
            'a negative time' => 't=-'.$this->now.',v1='.$mac,
            'two times' => 't='.$this->now.',t='.$this->now.',v1='.$mac,
            'only the old scheme' => 't='.$this->now.',v0='.$mac,
            'upper case' => 't='.$this->now.',v1='.strtoupper($mac),
            'a shortened signature' => 't='.$this->now.',v1='.substr($mac, 0, 32),
            'no separators' => 't='.$this->now.' v1='.$mac,
            'not a header at all' => 'paid=true',
            'the secret itself' => 't='.$this->now.',v1='.FakeStripe::WEBHOOK_SECRET,
            'very many signatures' => 't='.$this->now.str_repeat(',v1='.str_repeat('0', 64), 9).',v1='.$mac,
            'a very long header' => 't='.$this->now.',v1='.$mac.','.str_repeat('x=y,', 2000),
            'the time of another signing' => 't='.($this->now - 1).',v1='.$mac,
        ] as $what => $header) {
            $this->assertRefused(self::BODY, $header, $what);
        }
    }

    public function test_the_body_altered_by_a_single_byte_is_refused(): void
    {
        $signature = $this->sign(self::BODY);

        foreach ([
            str_replace('cs_test_FAKE0001', 'cs_test_FAKE0002', self::BODY),
            self::BODY."\n",
            ' '.self::BODY,
            str_replace('":', '": ', self::BODY),
            (string) json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT),
        ] as $altered) {
            $this->assertRefused($altered, $signature, 'An altered body');
        }

        // Read again and written again by something on the way, it is no longer the same bytes even when it means the same.
        $this->assertNotSame(self::BODY, (string) json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT));
    }

    public function test_a_signature_older_or_newer_than_the_tolerance_is_refused(): void
    {
        $this->gateway()->readMessage(self::BODY, $this->sign(self::BODY, at: $this->now - 300));
        $this->gateway()->readMessage(self::BODY, $this->sign(self::BODY, at: $this->now + 300));

        $this->assertRefused(self::BODY, $this->sign(self::BODY, at: $this->now - 301), 'Too old');
        $this->assertRefused(self::BODY, $this->sign(self::BODY, at: $this->now + 301), 'From too far ahead');

        // The tolerance is never none: nought would mean no check at all.
        config(['shop.stripe.webhook_tolerance_seconds' => 0]);
        $this->gateway()->readMessage(self::BODY, $this->sign(self::BODY));
        $this->assertRefused(self::BODY, $this->sign(self::BODY, at: $this->now - 2), 'Older than a second, with the least tolerance there is');
        $this->assertFalse(WebhookSignature::holds(self::BODY, $this->sign(self::BODY, at: 1), [FakeStripe::WEBHOOK_SECRET], 0, $this->now));
    }

    public function test_the_same_message_posted_again_later_is_refused_once_it_is_old(): void
    {
        $signature = $this->sign(self::BODY);
        $this->gateway()->readMessage(self::BODY, $signature);

        // Within the tolerance it is the same message, with the same identifier, which the shop applies once.
        $this->travel(4)->minutes();
        $this->assertSame('evt_test_FAKE0001', $this->gateway()->readMessage(self::BODY, $signature)->id);

        $this->travel(2)->minutes();
        $this->assertRefused(self::BODY, $signature, 'A replay');

        // Stripe's own retry is signed anew, and believed.
        $this->gateway()->readMessage(self::BODY, FakeStripe::signature(self::BODY, FakeStripe::WEBHOOK_SECRET, now()->getTimestamp()));
    }

    public function test_while_a_secret_is_rolled_both_the_new_and_the_old_are_believed(): void
    {
        $old = 'whsec_OLDPLACEHOLDER';
        $this->assertRefused(self::BODY, $this->sign(self::BODY, $old), 'The old secret, not set');

        config(['shop.stripe.webhook_secret_previous' => $old]);
        $this->gateway()->readMessage(self::BODY, $this->sign(self::BODY, $old));
        $this->gateway()->readMessage(self::BODY, $this->sign(self::BODY));

        // As Stripe sends it during a roll: one time, a signature for each secret, in either order, with entries the site is to ignore.
        $new = substr($this->sign(self::BODY), strlen('t='.$this->now.',v1='));
        $third = hash_hmac('sha256', $this->now.'.'.self::BODY, 'whsec_SOMEBODYELSES');
        $this->gateway()->readMessage(self::BODY, 'v0=ignored,v1='.$third.',t='.$this->now.',v1='.$new.',secret=xy,destination=we_FAKE,payload=snapshot');
        $this->assertRefused(self::BODY, 't='.$this->now.',v1='.$third, 'Neither of the site\'s secrets');

        // An empty "previous" is no secret, and never matches the signature of an empty key.
        config(['shop.stripe.webhook_secret_previous' => '']);
        $this->assertRefused(self::BODY, $this->sign(self::BODY, ''), 'Signed with nothing');
    }

    public function test_a_believed_message_that_is_not_an_event_of_this_sites_mode_is_refused(): void
    {
        foreach ([
            'not JSON' => 'paid',
            'a list' => '[]',
            'no identifier' => '{"object":"event","type":"checkout.session.completed","created":1,"livemode":false,"data":{"object":{}}}',
            'not an event' => '{"id":"evt_test_FAKE1","object":"checkout.session","type":"x","created":1,"livemode":false,"data":{"object":{}}}',
            'the thin format' => '{"id":"evt_test_FAKE1","object":"v2.core.event","type":"v1.checkout.session.completed","created":"2026-12-07T10:00:00Z","livemode":false,"related_object":{"id":"cs_test_FAKE"}}',
            'no data' => '{"id":"evt_test_FAKE1","object":"event","type":"checkout.session.completed","created":1,"livemode":false}',
            'no time' => '{"id":"evt_test_FAKE1","object":"event","type":"checkout.session.completed","livemode":false,"data":{"object":{}}}',
            'no mode' => '{"id":"evt_test_FAKE1","object":"event","type":"checkout.session.completed","created":1,"data":{"object":{}}}',
            'the live mode, on a site that uses test keys' => str_replace('"livemode":false', '"livemode":true', self::BODY),
        ] as $what => $body) {
            $this->assertRefused($body, $this->sign($body), $what);
        }
    }

    public function test_each_kind_of_event_becomes_the_shops_own_kind_and_names_what_to_ask_about(): void
    {
        $session = ['id' => 'cs_test_FAKE0001', 'object' => 'checkout.session', 'payment_intent' => 'pi_test_FAKE0001'];
        $refund = ['id' => 're_test_FAKE0001', 'object' => 'refund', 'payment_intent' => 'pi_test_FAKE0001', 'charge' => 'ch_test_FAKE0001'];
        $charge = ['id' => 'ch_test_FAKE0001', 'object' => 'charge', 'payment_intent' => ['id' => 'pi_test_FAKE0001', 'object' => 'payment_intent']];
        $dispute = ['id' => 'du_test_FAKE0001', 'object' => 'dispute', 'payment_intent' => 'pi_test_FAKE0001', 'charge' => 'ch_test_FAKE0001'];

        foreach ([
            ['checkout.session.completed', $session, GatewayEventKind::CheckoutCompleted, 'cs_test_FAKE0001', null],
            ['checkout.session.async_payment_succeeded', $session, GatewayEventKind::CheckoutCompleted, 'cs_test_FAKE0001', null],
            ['checkout.session.async_payment_failed', $session, GatewayEventKind::CheckoutCompleted, 'cs_test_FAKE0001', null],
            ['checkout.session.expired', $session, GatewayEventKind::CheckoutExpired, 'cs_test_FAKE0001', null],
            ['refund.created', $refund, GatewayEventKind::RefundChanged, null, 'pi_test_FAKE0001'],
            ['refund.updated', $refund, GatewayEventKind::RefundChanged, null, 'pi_test_FAKE0001'],
            ['refund.failed', $refund, GatewayEventKind::RefundChanged, null, 'pi_test_FAKE0001'],
            ['charge.refund.updated', $refund, GatewayEventKind::RefundChanged, null, 'pi_test_FAKE0001'],
            ['charge.refunded', $charge, GatewayEventKind::RefundChanged, null, 'pi_test_FAKE0001'],
            ['charge.dispute.created', $dispute, GatewayEventKind::PaymentDisputed, null, 'pi_test_FAKE0001'],
            ['charge.dispute.closed', $dispute, GatewayEventKind::PaymentDisputed, null, 'pi_test_FAKE0001'],
            ['charge.dispute.funds_withdrawn', $dispute, GatewayEventKind::PaymentDisputed, null, 'pi_test_FAKE0001'],
            // Names nothing the site can ask about: noted, and no more.
            ['refund.created', [...$refund, 'payment_intent' => null], GatewayEventKind::Other, null, null],
            ['charge.dispute.created', ['id' => 'du_test_FAKE0002', 'object' => 'dispute'], GatewayEventKind::Other, null, null],
            ['checkout.session.completed', ['object' => 'checkout.session'], GatewayEventKind::Other, null, null],
            // Kinds the site did not ask for.
            ['payment_intent.succeeded', ['id' => 'pi_test_FAKE0001', 'object' => 'payment_intent'], GatewayEventKind::Other, null, null],
            ['customer.created', ['id' => 'cus_test_FAKE0001', 'object' => 'customer', 'email' => 'buyer@example.test'], GatewayEventKind::Other, null, null],
        ] as [$type, $object, $kind, $reference, $payment]) {
            $made = $this->stripe->event($type, $object);
            $event = $this->gateway()->readMessage($made['body'], $made['signature']);

            $this->assertSame([$made['id'], $kind, $reference, $payment], [$event->id, $event->kind, $event->reference, $event->paymentReference], $type);
        }
    }

    public function test_what_a_message_states_carries_no_buyer(): void
    {
        $made = $this->stripe->event('checkout.session.completed', [
            'id' => 'cs_test_FAKE0001', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid', 'currency' => 'usd',
            'amount_subtotal' => 12000, 'amount_total' => 13500, 'client_reference_id' => '4827-1936', 'payment_intent' => 'pi_test_FAKE0001',
            'customer_details' => ['email' => 'buyer@example.test', 'name' => 'Made Up Buyer'],
            'collected_information' => ['shipping_details' => ['name' => 'Made Up Recipient', 'address' => ['line1' => '1 Made Up Road']]],
        ]);
        $event = $this->gateway()->readMessage($made['body'], $made['signature']);

        $this->assertNotNull($event->facts);
        $this->assertSame([true, 13500, 'pi_test_FAKE0001'], [$event->facts->paid, $event->facts->totalCents, $event->facts->paymentReference]);
        $this->assertNull($event->facts->customer);
        $this->assertStringNotContainsString('Made Up', (string) json_encode($event->facts->toStoredArray()));
        $this->assertStringNotContainsString('buyer@', print_r($event, true));
    }
}
