<?php

namespace Tests\Feature\Studio;

use App\Enums\Availability;
use App\Enums\SalesMethod;
use App\Models\Artwork;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Saving\ArtworkForm;
use App\Shop\Checkout\LineRequest;
use App\Support\Studio\ArtworkSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * How the original is offered, as the studio asks it: one question, "Shown
 * only / Not for sale" or "For sale", over two stored facts that stay apart
 * (how it is sold, `sales_method`; whether it can be had, `availability`,
 * D-178).
 *
 * - A new piece starts as shown only and not for sale. Pieces that exist
 *   keep what is stored: nothing is reset or reread because the starting
 *   point changed, and a save that does not touch the question changes
 *   neither fact.
 * - Each answer the form can send is stored as sent.
 * - What the shop holds or sold stays the shop's to say.
 * - Prints are a separate matter.
 */
class ArtworkOfferingTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;
    use WorksWithPhotos;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function save(Artwork $piece, array $changes): TestResponse
    {
        $stored = Artwork::withTrashed()->findOrFail($piece->id);

        return $this->actingAs($this->editor)->putJson("/studio/artwork/{$piece->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => $stored->lock_version,
            'values' => [...app(ArtworkForm::class)->values($stored), ...$changes],
        ]);
    }

    /**
     * @return array{string, string}
     */
    private function stored(Artwork $piece): array
    {
        $row = DB::table('artworks')->where('id', $piece->id)->first(['sales_method', 'availability']);

        return [(string) $row?->sales_method, (string) $row?->availability];
    }

    public function test_a_new_piece_starts_as_shown_only_and_not_for_sale(): void
    {
        $this->assertSame([SalesMethod::DisplayOnly, Availability::NotForSale], [(new Artwork)->sales_method, (new Artwork)->availability]);

        // The wizard's first step forward makes the draft.
        $this->actingAs($this->editor)->post('/studio/artwork', ['step' => 'about'])->assertRedirect();
        $piece = Artwork::query()->sole();

        $this->assertSame(['display_only', 'not_for_sale'], $this->stored($piece));
        $this->get("/studio/artwork/{$piece->id}/add?step=selling")->assertInertia(fn (Assert $page) => $page
            ->where('piece.values.sales_method', 'display_only')
            ->where('piece.values.availability', 'not_for_sale')
            ->where('piece.values.price', ''));
    }

    public function test_pieces_made_before_keep_what_is_stored_whatever_a_new_piece_starts_as(): void
    {
        // As every piece was stored before there was a choice: the column's
        // own default, written by the database and not by the model.
        DB::table('artworks')->insert(['title' => 'Old stone', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $piece = Artwork::query()->sole();

        $this->assertSame(['fixed_price', 'not_for_sale'], $this->stored($piece));
        $this->assertSame(SalesMethod::FixedPrice, $piece->sales_method);
        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('piece.values.sales_method', 'fixed_price')
            ->where('piece.values.availability', 'not_for_sale'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function everyStoredPair(): array
    {
        $pairs = [];

        foreach (['fixed_price', 'display_only'] as $method) {
            foreach (['not_for_sale', 'available', 'sold'] as $availability) {
                $pairs["{$method} and {$availability}"] = [$method, $availability];
            }
        }

        return $pairs;
    }

    #[DataProvider('everyStoredPair')]
    public function test_saving_something_else_changes_neither_stored_fact(string $method, string $availability): void
    {
        foreach (['draft', 'published'] as $status) {
            $piece = Artwork::factory()->create(['sales_method' => $method, 'availability' => $availability, 'price_cents' => 12000]);
            $this->upload($this->editor, $piece)->forceFill(['alt_text' => 'A fox asleep on a stone'])->save();

            if ($status === 'published') {
                $piece->refresh()->publish();
            }

            // Opened and saved with an unrelated change, as the editor
            // sends it: the whole state, the two facts as they were read.
            $this->save($piece, ['summary' => 'Changed only this'])->assertOk()
                ->assertJsonPath('record.values.sales_method', $method)
                ->assertJsonPath('record.values.availability', $availability);

            $this->assertSame([$method, $availability], $this->stored($piece), "{$status}: {$method} and {$availability}");
            $this->assertSame('Changed only this', $piece->refresh()->summary);
            $this->assertSame(12000, $piece->price_cents);
        }
    }

    public function test_each_answer_of_the_form_is_stored_as_sent(): void
    {
        $piece = Artwork::factory()->create(['sales_method' => 'display_only', 'availability' => 'not_for_sale', 'price_cents' => null]);

        // "For sale": at a set price and available; the price can follow in a draft.
        $this->save($piece, ['sales_method' => 'fixed_price', 'availability' => 'available', 'price' => '120'])->assertOk();
        $this->assertSame(['fixed_price', 'available'], $this->stored($piece));

        // For sale, then Sold.
        $this->save($piece, ['availability' => 'sold'])->assertOk();
        $this->assertSame(['fixed_price', 'sold'], $this->stored($piece));

        // "Shown only / Not for sale" of a sold piece: sold stays a fact.
        $this->save($piece, ['sales_method' => 'display_only'])->assertOk();
        $this->assertSame(['display_only', 'sold'], $this->stored($piece));
        $this->assertSame(12000, $piece->refresh()->price_cents, 'the price she recorded is kept');

        // For sale again: still sold; then available.
        $this->save($piece, ['sales_method' => 'fixed_price'])->assertOk();
        $this->save($piece, ['availability' => 'available'])->assertOk();
        $this->assertSame(['fixed_price', 'available'], $this->stored($piece));

        // "Shown only / Not for sale" of an available piece: not for sale.
        $this->save($piece, ['sales_method' => 'display_only', 'availability' => 'not_for_sale'])->assertOk();
        $this->assertSame(['display_only', 'not_for_sale'], $this->stored($piece));
    }

    public function test_the_list_says_what_a_piece_is_for_every_combination(): void
    {
        $line = function (string $method, string $availability, ?int $cents): array {
            $piece = Artwork::factory()->create(['sales_method' => $method, 'availability' => $availability, 'price_cents' => $cents]);
            $row = ArtworkSummary::forList($piece->load('category', 'photographs'));

            return [$row['availability'], $row['price']];
        };

        $this->assertSame(['Available', '$120'], $line('fixed_price', 'available', 12000));
        $this->assertSame(['Available', null], $line('fixed_price', 'available', null));
        $this->assertSame(['Sold', '$120'], $line('fixed_price', 'sold', 12000));
        $this->assertSame(['On hold', '$120'], $line('fixed_price', 'on_hold', 12000));
        // Shown only, or not for sale: nothing of selling, and a price kept
        // on record is not listed as if it were asked.
        $this->assertSame([null, null], $line('fixed_price', 'not_for_sale', 12000));
        $this->assertSame([null, null], $line('display_only', 'not_for_sale', null));
        $this->assertSame([null, null], $line('display_only', 'available', 12000));
        $this->assertSame([null, null], $line('display_only', 'sold', 12000));
    }

    public function test_prints_are_apart_from_how_the_original_is_offered(): void
    {
        $piece = Artwork::factory()->create(['sales_method' => 'display_only', 'availability' => 'not_for_sale']);

        $this->save($piece, ['prints' => [['id' => null, 'label' => 'A4', 'price' => '45', 'stock' => '']]])->assertOk();
        $this->assertSame(['display_only', 'not_for_sale'], $this->stored($piece));
        $this->assertSame(1, $piece->printOptions()->count());

        // And the other way: answering the question leaves the prints alone.
        $this->save($piece, ['sales_method' => 'fixed_price', 'availability' => 'available', 'price' => '300'])->assertOk();
        $this->save($piece, ['sales_method' => 'display_only', 'availability' => 'not_for_sale'])->assertOk();
        $this->assertSame(['A4', 4500], [$piece->printOptions()->sole()->label, $piece->printOptions()->sole()->price_cents]);
        $this->assertTrue(Artwork::query()->withPrintsOnOffer()->whereKey($piece->id)->exists());
    }

    public function test_while_a_buyer_is_paying_the_piece_stays_for_sale_and_on_hold(): void
    {
        $this->openTheShop();
        $piece = $this->pieceForSale(12000, ['title' => 'Sleeping fox']);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        $this->assertSame(['fixed_price', 'on_hold'], $this->stored($piece));

        // "Shown only / Not for sale" is refused in words, on its own field;
        // so is any availability set by hand, as before.
        $this->save($piece, ['sales_method' => 'display_only'])
            ->assertStatus(422)
            ->assertJsonPath('errors.sales_method.0', 'A buyer is paying for this piece right now, so it stays for sale. You can change this once their payment has gone through or their time has run out.');
        $this->save($piece, ['availability' => 'sold'])
            ->assertStatus(422)
            ->assertJsonPath('errors.availability.0', 'A buyer is paying for this piece right now, so it is on hold. You can change this once their payment has gone through or their time has run out.');
        $this->assertSame(['fixed_price', 'on_hold'], $this->stored($piece));

        // Everything else can still be saved.
        $this->save($piece, ['summary' => 'Curled up'])->assertOk();

        // The checkout closes unpaid: hers to change again.
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();
        $this->save($piece, ['sales_method' => 'display_only', 'availability' => 'not_for_sale'])->assertOk();
        $this->assertSame(['display_only', 'not_for_sale'], $this->stored($piece));
    }

    public function test_a_piece_sold_through_the_shop_stays_sold_however_it_is_then_shown(): void
    {
        $this->openTheShop();
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();

        $this->save($piece, ['availability' => 'available'])
            ->assertStatus(422)
            ->assertJsonPath('errors.availability.0', 'This piece was sold through the shop, so it stays Sold.');
        $this->save($piece, ['sales_method' => 'display_only', 'availability' => 'not_for_sale'])->assertStatus(422);
        $this->assertSame(['fixed_price', 'sold'], $this->stored($piece));

        // Showing it only is hers to choose; the sale stays recorded.
        $this->save($piece, ['sales_method' => 'display_only'])->assertOk();
        $this->assertSame(['display_only', 'sold'], $this->stored($piece));
        $this->assertSame(1, $order->refresh()->items()->count());
    }
}
