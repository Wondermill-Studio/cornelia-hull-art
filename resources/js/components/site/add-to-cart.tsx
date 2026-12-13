import { router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useId, useRef, useState } from 'react';
import { BusyLabel } from '@/components/site/busy-label';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type AddToCartProps = {
    /** Where the form posts (App\Http\Controllers\Shop\CartController::add). */
    href: string;
    /** The piece, by its public address. */
    piece: string;
    /** A print of it, by the size written on the page; none for the original. */
    print?: string;
    /** With a print: the most that may be asked for. */
    quantityMax?: number;
    /** What is added, for someone who cannot see where the button stands: "the A4 print of Heron". */
    what: string;
    /** With a print: why the number she asked for was not taken, said at its field. */
    quantityError?: string;
};

/** A name for one press of "Add to cart": random, and never used again. */
export function pressName(): string {
    const random = new Uint8Array(16);
    crypto.getRandomValues(random);

    return Array.from(random, (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');
}

/**
 * "Add to cart" for the original, "Add print to cart" for a print: an
 * ordinary form post. It names the piece by its address
 * and a print by its size, never a price and never a record's number; the
 * server looks everything up again. The page stays where it is: the answer
 * (what is now in the cart, or why not) arrives with the page's props.
 */
export function AddToCart({
    href,
    piece,
    print,
    quantityMax,
    what,
    quantityError,
}: AddToCartProps) {
    const id = useId();
    const [quantity, setQuantity] = useState('1');
    const [sending, setSending] = useState(false);
    // Set at once, not when the page next draws: two presses in one
    // moment are one press. The press also names itself, so that the
    // server adds once if it does arrive twice.
    const inFlight = useRef(false);

    const add = (event: FormEvent) => {
        event.preventDefault();

        if (sending || inFlight.current) {
            return;
        }

        inFlight.current = true;
        const press = pressName();

        router.post(
            href,
            print === undefined
                ? { piece, press }
                : { piece, print, quantity: quantity.trim(), press },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSending(true),
                onFinish: () => {
                    inFlight.current = false;
                    setSending(false);
                },
            },
        );
    };

    return (
        <form
            noValidate
            onSubmit={add}
            className="flex flex-wrap items-end gap-3"
        >
            {print !== undefined && (
                <div className="grid gap-1">
                    <Label htmlFor={id} className="text-small">
                        How many
                    </Label>
                    <Input
                        id={id}
                        name="quantity"
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={quantityMax}
                        value={quantity}
                        onChange={(event) => setQuantity(event.target.value)}
                        aria-invalid={quantityError ? true : undefined}
                        aria-describedby={
                            quantityError ? `${id}-error` : undefined
                        }
                        className="h-11 w-20 bg-background text-body md:text-body"
                    />
                </div>
            )}
            <Button
                type="submit"
                size="lg"
                disabled={sending}
                className="text-small tracking-caps uppercase"
            >
                <BusyLabel busy={sending} working="Adding…">
                    {print === undefined ? (
                        <span>
                            Add <span className="sr-only">{what} </span>to cart
                        </span>
                    ) : (
                        <span>
                            Add print <span className="sr-only">({what}) </span>
                            to cart
                        </span>
                    )}
                </BusyLabel>
            </Button>
            {print !== undefined && (
                // Beside the number it is about, inside the open panel.
                <p
                    id={`${id}-error`}
                    role="alert"
                    data-test="print-quantity-error"
                    className="basis-full text-body font-semibold text-destructive-foreground empty:hidden"
                >
                    {quantityError}
                </p>
            )}
        </form>
    );
}
