<?php

namespace Tests\Support\Shop;

use App\Enums\SeriesOrderMode;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\Series;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Requests\QuoteDraft;
use App\Shop\Requests\Quotes;
use App\Shop\Requests\Sending;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Requests and quotes for tests: a made-up person's request for a
 * commission or for a piece from a series, the quote Cornelia writes for
 * it, sent, and the buyer's presses on its page. Everything here is made
 * up. Used with RunsTheShop (and MakesSeries for a series request).
 *
 * @mixin TestCase
 */
trait MakesRequests
{
    /** The tokens of the quotes sent here, by the quote's id: the database keeps only their hashes. */
    protected array $quoteTokens = [];

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function commissionRequest(array $attributes = []): PieceRequest
    {
        return PieceRequest::factory()->create([
            'name' => 'Rita Requester',
            'email' => 'rita@example.test',
            'message' => 'A heron on a flat river stone, for my mother.',
            ...$attributes,
        ])->refresh();
    }

    /**
     * A request for a piece from a series that Cornelia agrees first.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function seriesRequest(?Series $series = null, array $attributes = []): PieceRequest
    {
        $series ??= Series::factory()->create(['title' => 'Farmyard Animals', 'order_mode' => SeriesOrderMode::ApprovedFirst]);

        return PieceRequest::factory()->forSeries($series)->create([
            'name' => 'Sam Seriesasker',
            'email' => 'sam@example.test',
            'message' => 'Two sheep, please, with black faces.',
            'quantity' => 2,
            ...$attributes,
        ])->refresh();
    }

    /**
     * What the quote's form sends.
     *
     * @param  array<string, string>  $over
     * @return array<string, string>
     */
    protected function quoteForm(array $over = []): array
    {
        return [
            'title' => 'A heron on a river stone',
            'description' => "A grey heron standing in reeds, painted on a flat river stone about the size of a hand.\nSealed for indoors.",
            'price' => '180',
            'shipping' => '12.50',
            'lead_time' => 'Ready to send in about four weeks',
            'conditions' => 'Made for you, so it cannot be returned.',
            'valid_until' => now()->addDays(10)->toDateString(),
            ...$over,
        ];
    }

    /**
     * Cornelia writes and saves a quote for the request, without sending it.
     *
     * @param  array<string, string>  $over
     */
    protected function draftFor(PieceRequest $request, array $over = []): void
    {
        DB::table('requests')->where('id', $request->id)->update([
            'draft' => json_encode(QuoteDraft::fromInput($this->quoteForm($over))->toStoredArray(), JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * "Send to the buyer".
     *
     * @param  array<string, string>  $over
     */
    protected function sendQuote(PieceRequest $request, ?User $by = null, array $over = []): Sending
    {
        $this->draftFor($request, $over);
        $sending = app(Quotes::class)->send($request, $by ?? User::factory()->owner()->create());

        if ($sending->status === Sending::SENT && $sending->quote !== null) {
            $this->quoteTokens[$sending->quote->id] = (string) $sending->token;
        }

        return $sending;
    }

    /**
     * A quote that was sent and can be paid.
     *
     * @param  array<string, string>  $over
     */
    protected function sentQuote(?PieceRequest $request = null, array $over = []): Quote
    {
        $sending = $this->sendQuote($request ?? $this->commissionRequest(), over: $over);
        $this->assertSame(Sending::SENT, $sending->status);
        $this->assertNotNull($sending->quote);

        return $sending->quote->refresh();
    }

    /** The address of the quote's page, as its invitation gave it. */
    protected function quotePage(Quote $quote): string
    {
        return '/quote/'.$this->quoteTokens[$quote->id];
    }

    /** The buyer presses "Pay for this": the order whose payment page is now open. */
    protected function startPayingQuote(Quote $quote): Order
    {
        $this->post($this->quotePage($quote).'/pay')->assertRedirectContains('/fake-gateway/pay/');

        return Order::query()->where('quote_id', $quote->id)->orderByDesc('id')->firstOrFail();
    }

    /** The buyer pays at the payment page, and the provider's message arrives. */
    protected function payQuote(Quote $quote): Order
    {
        $order = $this->startPayingQuote($quote);
        $this->deliver(Control::pay($this->referenceOf($order), Control::madeUpBuyer()))->assertOk();

        return $order->refresh();
    }
}
