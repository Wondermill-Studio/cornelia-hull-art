<?php

namespace App\Shop\Cart;

use App\Enums\OrderItemKind;
use App\Enums\PaymentState;
use App\Models\Order;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Str;

/**
 * A visitor's cart, kept in her session on the server (plan section 4): no
 * account, no cart table, and nothing of it in the browser but the
 * session's own cookie. It holds references and quantities, never prices.
 * Putting something in a cart holds nothing.
 *
 * Rules kept here, whatever asks:
 *
 * - An original is in a cart at most once.
 * - A print size is on one line; adding it again adds to the quantity,
 *   up to `shop.cart.max_quantity`.
 * - At most `shop.cart.max_lines` lines.
 *
 * **The submission key** (plan section 5, "Starting") is issued with the
 * cart page and kept here. The same key is sent with every press of
 * "Check out" for the same cart, so a double press, a retry or the Back
 * button finds the same order. A new key is made only when that order
 * will not be paid (StartStatus::NotCompleted), when it was paid, or when
 * the cart is changed after a checkout was started with the key: a cart
 * that differs from what was ordered is a new form.
 *
 * **The order being paid.** When "Check out" has led to an order, its
 * number is remembered (`pending`), with whether the cart is still what
 * was ordered. settle() looks at that order when the cart is next read:
 *
 * - paid: the cart is emptied, if it is still what was ordered. The cart
 *   is cleared only then, never when checkout starts, so a visitor who
 *   comes back from the payment page without paying finds her cart as she
 *   left it, and "Check out" takes her back to the same payment page.
 * - will not be paid: the cart stays, with a new key.
 * - paid in a way that does not add up, so that a person must look at it:
 *   what the order holds leaves the cart, with a new key (see pending()).
 * - still waiting: nothing changes.
 *
 * **Which visitor.** visitor() is a random name for this session, made
 * when first asked for. It is what StartCheckout is told a checkout comes
 * from (CheckoutSubmission::$source), for the limits on holding without
 * paying (D-183). It says nothing about who she is and is never sent to
 * the browser.
 */
final class Cart
{
    private const KEY = 'shop.cart';

    private const VISITOR = 'shop.visitor';

    public function __construct(private readonly SessionManager $session) {}

    public static function maxLines(): int
    {
        return max(1, (int) config('shop.cart.max_lines', 30));
    }

    public static function maxQuantity(): int
    {
        return max(1, (int) config('shop.cart.max_quantity', 20));
    }

    /**
     * @return list<CartLine>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ((array) $this->read('lines', []) as $stored) {
            $line = CartLine::fromArray($stored, self::maxQuantity());

            if ($line !== null && count($lines) < self::maxLines()) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    public function isEmpty(): bool
    {
        return $this->lines() === [];
    }

    /** How many things are in it: the quantities added up. */
    public function count(): int
    {
        return array_sum(array_map(fn (CartLine $line): int => $line->quantity, $this->lines()));
    }

    public function line(string $ref): ?CartLine
    {
        foreach ($this->lines() as $line) {
            if (hash_equals($line->ref, $ref)) {
                return $line;
            }
        }

        return null;
    }

    public function hasOriginal(int $artworkId): bool
    {
        foreach ($this->lines() as $line) {
            if ($line->kind === OrderItemKind::Original && $line->artworkId === $artworkId) {
                return true;
            }
        }

        return false;
    }

    /** How many of a print size are in it. */
    public function quantityOfPrint(int $printOptionId): int
    {
        foreach ($this->lines() as $line) {
            if ($line->kind === OrderItemKind::Print && $line->printOptionId === $printOptionId) {
                return $line->quantity;
            }
        }

        return 0;
    }

    /**
     * Puts a line in. An original already there stays as it is; a print
     * size already there gets the quantities added.
     *
     * @return bool False when the cart is full and nothing was added.
     */
    public function add(CartLine $new): bool
    {
        $lines = $this->lines();

        foreach ($lines as $index => $line) {
            if (! $line->isSameListingAs($new)) {
                continue;
            }

            if ($line->kind === OrderItemKind::Print) {
                $lines[$index] = $line->withQuantity(min(self::maxQuantity(), $line->quantity + $new->quantity));
                $this->write($lines);
            }

            return true;
        }

        if (count($lines) >= self::maxLines()) {
            return false;
        }

        $this->write([...$lines, $new->withQuantity(min(self::maxQuantity(), $new->quantity))]);

        return true;
    }

    /** Sets how many of a line; only a line that can have more than one. */
    public function setQuantity(string $ref, int $quantity): bool
    {
        $lines = $this->lines();

        foreach ($lines as $index => $line) {
            if (hash_equals($line->ref, $ref) && $line->kind !== OrderItemKind::Original) {
                $lines[$index] = $line->withQuantity(min(self::maxQuantity(), max(1, $quantity)));
                $this->write($lines);

                return true;
            }
        }

        return false;
    }

    /** Sets the customer's note of a made-to-order line (D-174). */
    public function setNote(string $ref, ?string $note): bool
    {
        $lines = $this->lines();

        foreach ($lines as $index => $line) {
            if (hash_equals($line->ref, $ref) && $line->kind === OrderItemKind::MadeToOrder) {
                $lines[$index] = $line->withNote($note);
                $this->write($lines);

                return true;
            }
        }

        return false;
    }

    public function remove(string $ref): bool
    {
        $lines = $this->lines();
        $kept = array_values(array_filter($lines, fn (CartLine $line): bool => ! hash_equals($line->ref, $ref)));

        if (count($kept) === count($lines)) {
            return false;
        }

        $this->write($kept);

        return true;
    }

    // The submission key and the order being paid --------------------------

    /** The key of this cart's checkout form; made when first asked for. */
    public function submissionKey(): string
    {
        $key = $this->read('submission');

        if (! is_string($key) || ! Str::isUuid($key)) {
            $key = (string) Str::uuid();
            $this->put('submission', $key);
        }

        return $key;
    }

    /** "Check out" led to this order, for the cart as it is now. */
    public function startedCheckout(Order $order): void
    {
        $this->put('pending', ['order' => $order->id, 'same' => true]);
    }

    /** The order will not be paid: the next press is a new form. */
    public function newSubmission(): void
    {
        $this->forget('submission');
        $this->forget('pending');
    }

    /**
     * The order this cart's "Check out" led to, while it still waits for
     * its payment; settled first (see the class comment).
     *
     * @return array{order: Order, same: bool}|null
     */
    public function pending(): ?array
    {
        $pending = $this->read('pending');

        if (! is_array($pending) || ! is_int($pending['order'] ?? null)) {
            return null;
        }

        $order = Order::query()->whereKey($pending['order'])->first();
        $same = ($pending['same'] ?? false) === true;

        if ($order === null || $order->payment_state === PaymentState::NotCompleted) {
            $this->newSubmission();

            // Her cart is as she left it; she is told once why it is back
            // (lapsed()), whichever page noticed.
            if ($order !== null) {
                $this->put('lapsed', true);
            }

            return null;
        }

        if ($order->payment_state->wasPaid()) {
            if ($same) {
                $this->write([]);
            }

            $this->newSubmission();

            return null;
        }

        // The payment provider reported a payment that does not add up (a
        // wrong amount, say): nothing is called paid, a person looks at
        // it, and her order's page tells her so. She is not "still
        // paying", cannot cancel it herself, and it must not stand in the
        // way of her next order. What that order holds leaves her cart;
        // anything she added since stays. Said once (lookedInto()).
        if ($order->needsAttention()) {
            $held = $order->items()->where('kind', OrderItemKind::Original->value)->pluck('artwork_id')->all();

            $this->write($same ? [] : array_values(array_filter(
                $this->lines(),
                fn (CartLine $line): bool => ! ($line->kind === OrderItemKind::Original && in_array($line->artworkId, $held, true)),
            )));
            $this->newSubmission();
            $this->put('looked_into', true);

            return null;
        }

        return ['order' => $order, 'same' => $same];
    }

    /**
     * Whether the order this cart led to turned out to need a person's
     * attention since she was last told. Asked once: asking forgets it.
     */
    public function lookedInto(): bool
    {
        $lookedInto = $this->read('looked_into') === true;
        $this->forget('looked_into');

        return $lookedInto;
    }

    /**
     * Whether the order this cart led to closed unpaid since she was last
     * told. Asked once: asking forgets it.
     */
    public function lapsed(): bool
    {
        $lapsed = $this->read('lapsed') === true;
        $this->forget('lapsed');

        return $lapsed;
    }

    /** Brings the cart up to date with the order it led to, if any. */
    public function settle(): void
    {
        if ($this->read('pending') !== null) {
            $this->pending();
        }
    }

    /** A name for this visitor's session that says nothing about her. */
    public function visitor(): string
    {
        $store = $this->session->driver();
        $visitor = $store->get(self::VISITOR);

        if (! is_string($visitor) || strlen($visitor) !== 40) {
            $visitor = Str::random(40);
            $store->put(self::VISITOR, $visitor);
        }

        return $visitor;
    }

    // The session -----------------------------------------------------------

    /**
     * @param  list<CartLine>  $lines
     */
    private function write(array $lines): void
    {
        $this->put('lines', array_map(fn (CartLine $line): array => $line->toArray(), $lines));

        // A cart changed after its checkout started is a new form: the
        // order made from the old one is no longer what is in it.
        $pending = $this->read('pending');

        if (is_array($pending)) {
            $this->forget('submission');
            $this->put('pending', [...$pending, 'same' => false]);
        }
    }

    private function read(string $part, mixed $default = null): mixed
    {
        return $this->session->driver()->get(self::KEY.'.'.$part, $default);
    }

    private function put(string $part, mixed $value): void
    {
        $this->session->driver()->put(self::KEY.'.'.$part, $value);
    }

    private function forget(string $part): void
    {
        $this->session->driver()->forget(self::KEY.'.'.$part);
    }
}
