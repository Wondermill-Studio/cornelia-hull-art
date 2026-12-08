import { router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useId, useState } from 'react';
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
};

/**
 * "Add to cart": an ordinary form post. It names the piece by its address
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
}: AddToCartProps) {
    const id = useId();
    const [quantity, setQuantity] = useState('1');
    const [sending, setSending] = useState(false);

    const add = (event: FormEvent) => {
        event.preventDefault();

        if (sending) {
            return;
        }

        router.post(
            href,
            print === undefined
                ? { piece }
                : { piece, print, quantity: quantity.trim() },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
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
                        className="h-11 w-20 bg-background text-body md:text-body"
                    />
                </div>
            )}
            <Button
                type="submit"
                size="lg"
                variant={print === undefined ? 'default' : 'outline'}
                disabled={sending}
                className="text-small tracking-caps uppercase"
            >
                <span>
                    Add <span className="sr-only">{what} </span>to cart
                </span>
            </Button>
        </form>
    );
}
