<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaymentMessageController;
use App\Payments\CustomerFacts;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\Gateways;
use App\Shop\Checkout\ReceiveMessage;
use App\Shop\Money;
use App\Site\PublicPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * FAKE. The fake gateway's payment page: where a visitor "pays" in
 * development and in the browser tests. No money moves, and nothing here
 * is part of the shop: it stands where Stripe's own page will stand, on
 * the far side of App\Payments\PaymentGateway.
 *
 * It exists only where the fake gateway is the one taking payment, and
 * never in production: its routes are not registered there
 * (routes/web.php), and here every request is refused again unless the
 * active gateway is the fake one, which App\Payments\Gateways never
 * allows in production.
 *
 * What a press does, each through App\Payments\Fake\FakeGatewayControl:
 *
 * - pay: the page is paid, with the made-up buyer typed in the form; the
 *   gateway's signed message is delivered; the buyer goes to her order.
 * - pay, and lose the message: paid, and the message is never delivered,
 *   so the order's page has to find out by asking (reconciliation).
 * - pay a wrong amount: the gateway states a total that is not the
 *   order's; the shop must not call that paid.
 * - pay late: a payment made in the page's last moment.
 * - let the page run out: it closes unpaid, and says so by message.
 * - leave: nothing changes; the buyer goes back to her cart, and the
 *   page stays open until its time comes.
 *
 * The message is delivered inside this request, by the same controller
 * that receives a real one, with the same signature check: the
 * development server answers one request at a time, so it cannot post to
 * itself.
 */
final class FakeGatewayController extends Controller
{
    public const ACTIONS = ['pay', 'pay-lose-message', 'pay-wrong-amount', 'pay-late', 'expire', 'leave'];

    public function show(Request $request, string $reference, PublicPage $page, Gateways $gateways): Response
    {
        $checkout = $this->checkout($reference, $gateways);
        $buyer = Control::madeUpBuyer();

        $response = $page->render('site/fake-gateway', 'Test payment page', null, [
            'checkout' => [
                'order' => $checkout['order'],
                'lines' => array_map(fn (array $line): array => [
                    'title' => (string) ($line['title'] ?? ''),
                    'quantity' => (int) ($line['quantity'] ?? 1),
                    'amount' => Money::cents((int) ($line['unit_price_cents'] ?? 0))->formatExact(),
                ], $checkout['lines']),
                'subtotal' => Money::cents($checkout['subtotalCents'])->formatExact(),
                'shipping' => Money::cents($checkout['shippingCents'])->formatExact(),
                'total' => Money::cents($checkout['subtotalCents'] + $checkout['shippingCents'])->formatExact(),
                'open' => $checkout['open'],
                'paid' => $checkout['paid'],
            ],
            'buyer' => [
                'name' => (string) $buyer->name,
                'email' => (string) $buyer->email,
                'line1' => (string) $buyer->line1,
                'line2' => '',
                'city' => (string) $buyer->city,
                'state' => (string) $buyer->state,
                'postal_code' => (string) $buyer->postalCode,
            ],
            'action' => route('fake-gateway.act', ['reference' => $reference], absolute: false),
            'orderHref' => $checkout['successUrl'],
            'cartHref' => $checkout['cancelUrl'],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function act(Request $request, string $reference, Gateways $gateways, ReceiveMessage $messages): Response
    {
        $checkout = $this->checkout($reference, $gateways);
        $back = route('fake-gateway.pay', ['reference' => $reference], absolute: false);
        $action = $request->input('action');

        if (! is_string($action) || ! in_array($action, self::ACTIONS, true)) {
            throw new NotFoundHttpException;
        }

        if ($action === 'leave') {
            return Inertia::location($checkout['cancelUrl']);
        }

        try {
            if ($action === 'expire') {
                $this->deliver(Control::expire($reference), $gateways, $messages);

                return Inertia::location($checkout['cancelUrl']);
            }

            $buyer = $this->buyer($request, $back);

            if ($action === 'pay-wrong-amount') {
                Control::misstate($reference, ['total_cents' => $checkout['subtotalCents'] + $checkout['shippingCents'] + 100]);
            }

            $message = Control::pay($reference, $buyer, late: $action === 'pay-late');
        } catch (LogicException $refused) {
            // The fake gateway's own words: a page that is closed, paid or out of time.
            throw ValidationException::withMessages(['action' => $refused->getMessage()])->redirectTo($back);
        }

        if ($action !== 'pay-lose-message') {
            $this->deliver($message, $gateways, $messages);
        }

        return Inertia::location($checkout['successUrl']);
    }

    /**
     * The gateway's message, signed, through the door a real one comes in
     * by. If it cannot be taken in, it is simply a message that did not
     * arrive: the shop finds out by asking.
     */
    private function deliver(int $message, Gateways $gateways, ReceiveMessage $messages): void
    {
        $signed = Control::signed($message);
        $request = Request::create(route('payments.messages', ['gateway' => Gateways::FAKE]), 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.strtoupper(str_replace('-', '_', FakeGateway::SIGNATURE_HEADER)) => $signed['signature'],
        ], content: $signed['body']);

        try {
            app(PaymentMessageController::class)($request, Gateways::FAKE, $gateways, $messages);
        } catch (Throwable $error) {
            Log::warning('The fake payment page could not deliver its message.', ['error' => $error::class]);
        }
    }

    /** The made-up buyer typed in the form. */
    private function buyer(Request $request, string $back): CustomerFacts
    {
        $validator = validator($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:filter', 'max:190'],
            'line1' => ['required', 'string', 'max:190'],
            'line2' => ['nullable', 'string', 'max:190'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', 'string', 'max:60'],
            'postal_code' => ['required', 'string', 'max:20'],
        ], [
            'required' => 'Fill this in (a made-up one will do).',
            'email' => 'That does not look like an email address.',
            'max' => 'That is too long.',
        ]);

        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo($back);
        }

        /** @var array<string, string|null> $typed */
        $typed = $validator->validated();

        return new CustomerFacts(
            email: $typed['email'],
            name: $typed['name'],
            shippingName: $typed['name'],
            line1: $typed['line1'],
            line2: ($typed['line2'] ?? '') !== '' ? $typed['line2'] : null,
            city: $typed['city'],
            state: $typed['state'],
            postalCode: $typed['postal_code'],
            country: 'US',
        );
    }

    /**
     * @return array{order: string, lines: list<array<string, mixed>>, subtotalCents: int, shippingCents: int, open: bool, paid: bool, closesAt: string, successUrl: string, cancelUrl: string}
     */
    private function checkout(string $reference, Gateways $gateways): array
    {
        if (app()->environment('production') || $gateways->name() !== Gateways::FAKE) {
            throw new NotFoundHttpException;
        }

        return Control::pageOf($reference) ?? throw new NotFoundHttpException;
    }
}
