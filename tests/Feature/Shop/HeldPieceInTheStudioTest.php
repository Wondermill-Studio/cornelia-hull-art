<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Models\Artwork;
use App\Models\PrintOption;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Saving\ArtworkForm;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartStatus;
use App\Shop\PrintStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * What the studio and the public pages see of a piece while the shop holds
 * it (plan section 7: "Cornelia edits, or marks Sold, a piece that is
 * held"), and what happens to a print size that an order names when she
 * removes it from the piece.
 *
 * `artworks.availability` stays the one place both read; the shop keeps it
 * in step with its holds (App\Shop\PieceAvailability).
 */
class HeldPieceInTheStudioTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop();
        $this->editor = User::factory()->editor()->create();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function save(Artwork $piece, array $changes, ?int $lockVersion = null): TestResponse
    {
        $stored = Artwork::withTrashed()->findOrFail($piece->id);

        return $this->actingAs($this->editor)->putJson("/studio/artwork/{$piece->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => $lockVersion ?? $stored->lock_version,
            'values' => [...app(ArtworkForm::class)->values($stored), ...$changes],
        ]);
    }

    public function test_the_studio_shows_the_hold_and_refuses_to_mark_a_held_piece_sold_or_anything_else_by_hand(): void
    {
        $piece = $this->pieceForSale(12000, ['title' => 'Sleeping fox']);
        $before = $piece->lock_version;
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        // The studio and the public page read the one availability, which
        // now says so.
        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('piece.values.availability', 'on_hold'));
        $this->get('/artwork/'.$piece->refresh()->slug)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('piece.original.state', 'on-hold'));

        // An editor that was open before the hold is told the piece changed
        // somewhere else; it does not save its old "Available" over it.
        $this->save($piece, ['availability' => 'available'], lockVersion: $before)->assertStatus(409);

        // Marking it Sold by hand, or anything else, is refused while the hold lasts.
        foreach (['sold', 'available', 'not_for_sale'] as $byHand) {
            $this->save($piece, ['availability' => $byHand])
                ->assertStatus(422)
                ->assertJsonPath('errors.availability.0', 'A buyer is paying for this piece right now, so it is on hold. You can change this once their payment has gone through or their time has run out.');
        }
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // Everything else about it can still be edited, and the buyer's
        // order keeps the words and the price it was made with.
        $this->save($piece, ['title' => 'Sleeping fox, curled', 'price' => '150'])->assertOk();
        $this->assertSame(['Sleeping fox, curled', 15000, Availability::OnHold], [$piece->refresh()->title, $piece->price_cents, $piece->availability]);
        $this->assertSame(['Sleeping fox', 12000], [$order->items()->firstOrFail()->title, $order->items()->firstOrFail()->unit_price_cents]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());

        // The checkout closes unpaid: available again, and hers to change.
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->save($piece, ['availability' => 'sold'])->assertOk();
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
    }

    public function test_a_piece_sold_through_the_shop_stays_sold(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();

        $this->save($piece, ['availability' => 'available'])
            ->assertStatus(422)
            ->assertJsonPath('errors.availability.0', 'This piece was sold through the shop, so it stays Sold.');
        $this->save($piece, ['summary' => 'Gone to a good home'])->assertOk();

        $this->assertSame([Availability::Sold, 'Gone to a good home'], [$piece->refresh()->availability, $piece->summary]);
        // A refund changes none of that either.
        $this->deliver(Control::refund($this->referenceOf($order)))->assertOk();
        $this->assertSame([PaymentState::Refunded, Availability::Sold], [$order->refresh()->payment_state, $piece->refresh()->availability]);
        $this->save($piece, ['availability' => 'available'])->assertStatus(422);
    }

    public function test_a_print_size_an_order_names_is_taken_off_sale_not_deleted_when_she_removes_it(): void
    {
        $piece = $this->pieceForSale();
        $held = $this->printOf($piece, 4500, stock: 5, label: 'A4');
        $bought = $this->printOf($piece, 9000, label: 'A3');
        $unused = $this->printOf($piece, 2000, label: 'Postcard');
        $waiting = $this->orderAtThePaymentPage(LineRequest::print($held->id, 2));
        $paid = $this->orderAtThePaymentPage(LineRequest::print($bought->id));
        $this->deliver(Control::pay($this->referenceOf($paid)))->assertOk();

        // She removes all three sizes from the piece.
        $this->save($piece, ['prints' => []])->assertOk()->assertJsonPath('record.values.prints', []);

        // One nobody ordered is gone, as before. The two that orders name
        // are kept, off sale, with what is held of them still counted.
        $this->assertNull(PrintOption::query()->find($unused->id));
        $this->assertSame([false, false], [$held->refresh()->is_active, $bought->refresh()->is_active]);
        $this->assertSame([$held->id, $bought->id], [$waiting->items()->firstOrFail()->print_option_id, $paid->items()->firstOrFail()->print_option_id]);
        $this->assertSame([ReservationState::Held], $waiting->reservations()->pluck('state')->all());
        $this->assertSame(2, PrintStock::reserved($held->id));

        // Off sale everywhere: the public page, the shop, the editor.
        $this->get('/artwork/'.$piece->refresh()->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->where('piece.prints', []));
        $this->assertSame(ChangeKind::Unavailable, $this->pressPay([LineRequest::print($held->id)])->changes[0]->kind);
        $this->save($piece, ['prints' => [['id' => $held->id, 'label' => 'A4', 'price' => '45', 'stock' => '']]])
            ->assertStatus(422)
            ->assertJsonPath('errors', fn (array $errors) => ($errors['prints.0.id'][0] ?? null) === 'This print is no longer on this piece. Reload the page.');

        // The buyer who was at the payment page can still pay for hers.
        $this->deliver(Control::pay($this->referenceOf($waiting)))->assertOk();
        $this->assertSame(PaymentState::Paid, $waiting->refresh()->payment_state);
        $this->assertSame([ReservationState::Taken], $waiting->reservations()->pluck('state')->all());

        // The same size offered again is the same row, back on sale, with
        // what was bought of it still counted against its stock.
        $this->save($piece, ['prints' => [['id' => null, 'label' => 'a4', 'price' => '50', 'stock' => '3']]])
            ->assertOk()
            ->assertJsonPath('record.values.prints.0.id', $held->id);
        $this->assertSame([true, 'a4', 5000, 3], [$held->refresh()->is_active, $held->label, $held->price_cents, $held->stock]);
        $this->assertSame(ChangeKind::FewerLeft, $this->pressPay([LineRequest::print($held->id, 2)])->changes[0]->kind);

        // Another size may take the name of one kept off sale.
        $this->save($piece, ['prints' => [
            ['id' => $held->id, 'label' => 'A3', 'price' => '50', 'stock' => '3'],
        ]])->assertOk();
        $this->assertSame('A3', $held->refresh()->label);
        $this->assertSame([false, $bought->id], [$bought->refresh()->is_active, $paid->items()->firstOrFail()->print_option_id]);
        $this->assertSame('Print, A3', $paid->items()->firstOrFail()->description);
        $this->assertSame(2, PrintOption::query()->where('artwork_id', $piece->id)->count());
    }

    public function test_sold_out_on_the_public_page_is_what_is_left_not_the_stock_number(): void
    {
        $piece = $this->pieceForSale();
        $limited = $this->printOf($piece, 4500, stock: 2, label: 'A4');
        $this->printOf($piece, 9000, stock: null, label: 'A3');
        $this->printOf($piece, 2000, stock: 0, label: 'Postcard');
        $page = fn () => $this->get('/artwork/'.$piece->refresh()->slug)->assertOk();
        $soldOut = fn (TestResponse $response): array => array_map(
            fn (array $print): bool => $print['soldOut'] ?? false,
            $response->viewData('page')['props']['piece']['prints'],
        );

        $this->assertSame([false, false, true], $soldOut($page()));

        // Both are held by a buyer at the payment page: none is left,
        // though the stock number still says two.
        $order = $this->orderAtThePaymentPage(LineRequest::print($limited->id, 2));
        $this->assertSame(2, $limited->refresh()->stock);
        $this->assertSame([true, false, true], $soldOut($page()));
        $this->assertSame(StartStatus::Changed, $this->pressPay([LineRequest::print($limited->id)])->status);

        // She does not pay: they are free again.
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();
        $this->assertSame([false, false, true], $soldOut($page()));
    }
}
