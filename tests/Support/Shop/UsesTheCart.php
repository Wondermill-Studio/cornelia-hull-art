<?php

namespace Tests\Support\Shop;

use App\Models\Artwork;
use App\Models\PrintOption;
use Illuminate\Testing\TestResponse;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * A visitor's steps through the shop's public pages: putting things in
 * the cart, reading the cart page, pressing "Check out". Every buyer here
 * is made up.
 *
 * @mixin TestCase
 * @mixin RunsTheShop
 * @mixin MakesPublicPieces
 */
trait UsesTheCart
{
    /** A piece on the site, for sale at a set price, with a photograph the site shows. */
    protected function sellable(int $priceCents = 12000, string $title = 'Heron at Dusk', array $attributes = []): Artwork
    {
        return $this->publicPiece(['title' => $title, 'availability' => 'available', 'price_cents' => $priceCents, ...$attributes]);
    }

    protected function addOriginal(Artwork $piece): TestResponse
    {
        return $this->post('/cart/items', ['piece' => $piece->slug]);
    }

    protected function addPrint(Artwork $piece, PrintOption|string $print, int|string $quantity = 1): TestResponse
    {
        return $this->post('/cart/items', ['piece' => $piece->slug, 'print' => is_string($print) ? $print : $print->label, 'quantity' => $quantity]);
    }

    /**
     * The cart page's props.
     *
     * @return array<string, mixed>
     */
    protected function cartPage(): array
    {
        $response = $this->get('/cart')->assertOk();

        /** @var array<string, mixed> $props */
        $props = $response->viewData('page')['props'];

        return $props;
    }

    /**
     * Presses "Check out" with what the cart page gave: as the page does.
     *
     * @param  array<string, mixed>|null  $form  What to send instead of the page's own form.
     */
    protected function checkOut(?array $form = null, bool $inertia = false): TestResponse
    {
        $form ??= json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);

        return $inertia
            ? $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])->post('/checkout', $form)
            : $this->post('/checkout', $form);
    }

    /**
     * The sentences the cart page says once, after a redirect to it.
     *
     * @return list<string>
     */
    protected function notices(): array
    {
        return $this->cartPage()['notices'];
    }
}
