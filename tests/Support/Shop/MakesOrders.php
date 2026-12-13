<?php

namespace Tests\Support\Shop;

use App\Models\Artwork;
use App\Models\Order;
use App\Models\PrintOption;
use App\Models\User;
use App\Payments\CustomerFacts;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\LineRequest;

/**
 * Orders for tests of what the studio and the emails do with them, bought
 * as a visitor buys (RunsTheShop). The buyer is made up, and her name,
 * address and email are words that appear nowhere else, so a test can
 * look for them where they must never be (the activity log, the logs).
 */
trait MakesOrders
{
    /** Words that only the made-up buyer's details contain. */
    protected const BUYER_MARKERS = ['Zephyrine', 'Quillfeather', 'zq.marker', '77 Marker Lane', 'Markerville', '99901'];

    protected ?Artwork $boughtPiece = null;

    protected ?PrintOption $boughtPrint = null;

    protected function markedBuyer(): CustomerFacts
    {
        return new CustomerFacts(
            email: 'zq.marker@example.com', name: 'Zephyrine Quillfeather', shippingName: 'Zephyrine Quillfeather',
            line1: '77 Marker Lane', line2: 'Flat 2', city: 'Markerville', state: 'OR', postalCode: '99901', country: 'US',
        );
    }

    /** An order at the payment page: an original and two copies of a print of it. */
    protected function unpaidOrder(bool $withPrint = true): Order
    {
        $this->boughtPiece = $this->pieceForSale(12000, ['title' => 'Heron at Dusk']);
        $lines = [LineRequest::original($this->boughtPiece->id)];

        if ($withPrint) {
            $this->boughtPrint = $this->printOf($this->boughtPiece, 4500, 10);
            $lines[] = LineRequest::print($this->boughtPrint->id, 2);
        }

        return $this->orderAtThePaymentPage(...$lines);
    }

    /** The buyer pays, and the payment provider's message arrives. */
    protected function payFor(Order $order): Order
    {
        $this->deliver(Control::pay($this->referenceOf($order), $this->markedBuyer()))->assertOk();

        return $order->refresh();
    }

    protected function paidOrder(bool $withPrint = true): Order
    {
        return $this->payFor($this->unpaidOrder($withPrint));
    }

    protected function administrator(): User
    {
        return User::factory()->administrator()->create(['name' => 'Cornelia Example']);
    }

    /** The props of the order's page in the studio. */
    protected function studioOrder(Order $order, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->administrator())->get('/studio/orders/'.$order->id)->assertOk()->viewData('page')['props']['order'];
    }
}
