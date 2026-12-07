<?php

namespace App\Http\Controllers;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Gateways;
use App\Shop\Checkout\ReceiveMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The address a payment gateway posts its messages to (routes/payments.php;
 * plan section 6, "The webhook").
 *
 * In this order, and nothing before its turn:
 *
 * 1. The gateway named in the address must be one this site can use. The
 *    fake one cannot be had in production.
 * 2. The message's signature is checked on its exact bytes as received,
 *    before the database or the cache is touched. A message that fails
 *    is refused (400) and nothing in it is read, stored or logged.
 *    Refusals, and only refusals, are counted per network address; past
 *    `shop.messages.refused_per_minute` the answer is 429. A message
 *    whose signature holds is never counted and never limited, so that
 *    nobody, whatever address requests seem to come from behind a proxy,
 *    can use the limit to keep the gateway's own messages out.
 * 3. The message is stored, and applied (App\Shop\Checkout\ReceiveMessage).
 * 4. The answer is 200 only when the message is finished: applied now, or
 *    stored and applied before. Otherwise 503: it is stored, and the
 *    gateway is to send it again.
 *
 * The answers say nothing more than that, to anyone.
 */
class PaymentMessageController extends Controller
{
    public function __invoke(Request $request, string $gateway, Gateways $gateways, ReceiveMessage $messages): JsonResponse
    {
        try {
            $from = $gateways->named($gateway);
        } catch (GatewayNotAvailable) {
            throw new NotFoundHttpException;
        }

        $body = (string) $request->getContent();

        if (strlen($body) > (int) config('shop.messages.max_bytes')) {
            return response()->json(['received' => false], 413);
        }

        try {
            $event = $from->readMessage($body, $request->headers->get($from->signatureHeader()));
        } catch (MessageRefused) {
            $key = 'payment-messages-refused|'.$request->ip();
            RateLimiter::hit($key, 60);

            return response()->json(['received' => false], RateLimiter::tooManyAttempts($key, (int) config('shop.messages.refused_per_minute') + 1) ? 429 : 400);
        }

        return $messages->receive($from, $event)
            ? response()->json(['received' => true])
            : response()->json(['received' => false], 503);
    }
}
