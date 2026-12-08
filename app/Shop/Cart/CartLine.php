<?php

namespace App\Shop\Cart;

use App\Enums\OrderItemKind;
use App\Shop\MadeToOrder\CustomerNotes;
use Illuminate\Support\Str;

/**
 * One line of a cart: a reference to what is wanted and how many. Never a
 * price, a title or anything else that is read from the listing: those
 * are read again from the database every time the cart is shown and when
 * checkout starts (plan section 4).
 *
 * - An original: the piece. Always one.
 * - A print: the print size, and a quantity.
 * - Something made to order (work package 6 fills carts with these; the
 *   shape is here so the cart need not change then): the series, the
 *   style chosen, the options chosen, and the customer's note (D-174).
 *
 * `ref` names the line to the page that shows it: a few random letters
 * made when the line is, so that no record's number is sent to a visitor
 * to say which line she means.
 *
 * fromArray() reads a line back from the session and gives null for
 * anything that is not exactly a line, so a session written by older code,
 * or tampered with, loses that line and nothing else.
 */
final readonly class CartLine
{
    /** The most characters of a customer's note; plain text. */
    public const NOTE_MAX = CustomerNotes::MAX;

    /** The most options one made-to-order line may name. */
    public const OPTIONS_MAX = 20;

    /**
     * @param  list<int>  $optionIds
     */
    private function __construct(
        public string $ref,
        public OrderItemKind $kind,
        public int $quantity = 1,
        public ?int $artworkId = null,
        public ?int $printOptionId = null,
        public ?int $seriesId = null,
        public ?int $seriesStyleId = null,
        public array $optionIds = [],
        public ?string $note = null,
    ) {}

    public static function original(int $artworkId): self
    {
        return new self(self::newRef(), OrderItemKind::Original, artworkId: $artworkId);
    }

    public static function print(int $printOptionId, int $quantity = 1): self
    {
        return new self(self::newRef(), OrderItemKind::Print, quantity: max(1, $quantity), printOptionId: $printOptionId);
    }

    /**
     * @param  list<int>  $optionIds
     */
    public static function madeToOrder(int $seriesId, ?int $seriesStyleId = null, array $optionIds = [], ?string $note = null, int $quantity = 1): self
    {
        $optionIds = array_values(array_unique(array_map(intval(...), $optionIds)));
        sort($optionIds);

        return new self(
            self::newRef(),
            OrderItemKind::MadeToOrder,
            quantity: max(1, $quantity),
            seriesId: $seriesId,
            seriesStyleId: $seriesStyleId,
            optionIds: array_slice($optionIds, 0, self::OPTIONS_MAX),
            note: self::tidyNote($note),
        );
    }

    public function withQuantity(int $quantity): self
    {
        return new self($this->ref, $this->kind, max(1, $quantity), $this->artworkId, $this->printOptionId, $this->seriesId, $this->seriesStyleId, $this->optionIds, $this->note);
    }

    public function withNote(?string $note): self
    {
        return new self($this->ref, $this->kind, $this->quantity, $this->artworkId, $this->printOptionId, $this->seriesId, $this->seriesStyleId, $this->optionIds, self::tidyNote($note));
    }

    /** Whether the other line asks for the same listing (an original, or a print size). */
    public function isSameListingAs(self $other): bool
    {
        return $this->kind === $other->kind && match ($this->kind) {
            OrderItemKind::Original => $this->artworkId === $other->artworkId,
            OrderItemKind::Print => $this->printOptionId === $other->printOptionId,
            // Two made-to-order lines are two things to make, each with its own note.
            OrderItemKind::MadeToOrder => false,
        };
    }

    /**
     * A customer's note as a cart keeps it (App\Shop\MadeToOrder\CustomerNotes):
     * plain text, nothing invisible in it, at most NOTE_MAX characters;
     * null when empty. It is shown escaped everywhere (D-174).
     *
     * The cut to length here only guards what a session may hold.
     * Whoever takes a note from a visitor checks it first
     * (CustomerNotes::problem()) and refuses one that is too long with a
     * sentence, so nothing she typed is dropped without a word.
     */
    public static function tidyNote(?string $note): ?string
    {
        $note = CustomerNotes::tidy($note);

        return $note === null ? null : mb_substr($note, 0, self::NOTE_MAX);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'ref' => $this->ref,
            'kind' => $this->kind->value,
            'quantity' => $this->quantity,
            'artwork' => $this->artworkId,
            'print' => $this->printOptionId,
            'series' => $this->seriesId,
            'style' => $this->seriesStyleId,
            'options' => $this->optionIds === [] ? null : $this->optionIds,
            'note' => $this->note,
        ], fn (mixed $value): bool => $value !== null);
    }

    public static function fromArray(mixed $stored, int $maxQuantity): ?self
    {
        if (! is_array($stored)) {
            return null;
        }

        $ref = $stored['ref'] ?? null;
        $kind = is_string($stored['kind'] ?? null) ? OrderItemKind::tryFrom($stored['kind']) : null;
        $quantity = $stored['quantity'] ?? null;
        $id = fn (string $key): ?int => is_int($stored[$key] ?? null) && $stored[$key] > 0 ? $stored[$key] : null;

        if (! is_string($ref) || preg_match('/\A[a-z0-9]{12}\z/', $ref) !== 1 || $kind === null
            || ! is_int($quantity) || $quantity < 1 || $quantity > $maxQuantity) {
            return null;
        }

        $options = $stored['options'] ?? [];
        $note = $stored['note'] ?? null;

        if (! is_array($options) || count($options) > self::OPTIONS_MAX || ($note !== null && ! is_string($note))) {
            return null;
        }

        foreach ($options as $option) {
            if (! is_int($option) || $option < 1) {
                return null;
            }
        }

        return match (true) {
            $kind === OrderItemKind::Original && $id('artwork') !== null && $quantity === 1 => new self($ref, $kind, 1, artworkId: $id('artwork')),
            $kind === OrderItemKind::Print && $id('print') !== null => new self($ref, $kind, $quantity, printOptionId: $id('print')),
            $kind === OrderItemKind::MadeToOrder && $id('series') !== null => new self($ref, $kind, $quantity, seriesId: $id('series'), seriesStyleId: $id('style'), optionIds: array_values($options), note: self::tidyNote($note)),
            default => null,
        };
    }

    private static function newRef(): string
    {
        return Str::lower(Str::random(12));
    }
}
