import { useId, useState } from 'react';
import { AddToCart } from '@/components/site/add-to-cart';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { cn } from '@/lib/utils';
import type { PrintOffer } from '@/types';

type PrintPurchaseProps = {
    /** Where "Add print to cart" posts (CartController::add). */
    href: string;
    /** The piece, by its public address. */
    piece: string;
    /** Its title, for the names of the controls. */
    title: string;
    /** Every size she offers; one that cannot be bought now is shown but cannot be chosen. */
    prints: PrintOffer[];
    /** The most of one size that may be asked for. */
    quantityMax: number;
    /** Why the number she asked for was not taken: said in the panel, at its field. */
    quantityError?: string;
    className?: string;
};

/**
 * Buying a print, kept out of the way until it is asked for: a "Buy a
 * print" button that opens a panel, in place under it, with the sizes as
 * one choice, how many, the chosen size's price and "Add print to cart".
 *
 * The panel is a disclosure (Radix Collapsible): the button says whether
 * it is open (`aria-expanded`) and what it opens (`aria-controls`), and
 * the panel unfolds with the site's motion tokens. It stays open after a
 * print is added, since the page is kept as it is.
 *
 * What can be bought, and at what price, is the server's to say (each
 * size's `canBuy`, `soldOut` and `price`); the form names the piece and the
 * size and never a price (AddToCart).
 */
export function PrintPurchase({
    href,
    piece,
    title,
    prints,
    quantityMax,
    quantityError,
    className,
}: PrintPurchaseProps) {
    const id = useId();
    // A refusal about how many is said inside the panel, so it is open then.
    const [open, setOpen] = useState(Boolean(quantityError));
    const [picked, setPicked] = useState<string | undefined>(undefined);
    // Her choice while it can still be bought; otherwise the first that can.
    const chosen =
        prints.find((print) => print.canBuy && print.label === picked) ??
        prints.find((print) => print.canBuy);

    if (!chosen) {
        return null;
    }

    return (
        <Collapsible
            open={open}
            onOpenChange={setOpen}
            data-test="print-purchase"
            className={cn('flex flex-col gap-3', className)}
        >
            <CollapsibleTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    className="self-start text-small tracking-caps uppercase"
                >
                    Buy a print
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent className="overflow-hidden ease-enter animation-duration-base data-[state=closed]:animate-collapsible-up data-[state=open]:animate-collapsible-down">
                <section
                    aria-labelledby={`${id}-title`}
                    data-test="print-panel"
                    className="flex flex-col gap-4 rounded-tile border border-border bg-card p-4 text-card-foreground sm:p-5"
                >
                    <h2 id={`${id}-title`} className="text-h4">
                        Prints
                    </h2>
                    <fieldset className="flex flex-col gap-2">
                        <legend className="mb-2 text-small text-muted-foreground">
                            Choose a size
                        </legend>
                        {prints.map((print) => (
                            <label
                                key={print.label}
                                className={cn(
                                    'flex min-h-11 items-center gap-3 rounded-md border border-border bg-background px-3 py-2 text-body text-foreground transition-colors',
                                    'has-checked:border-primary has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ring',
                                    print.canBuy
                                        ? 'cursor-pointer'
                                        : 'text-muted-foreground',
                                )}
                            >
                                <input
                                    type="radio"
                                    name={`${id}-size`}
                                    value={print.label}
                                    checked={print.label === chosen.label}
                                    disabled={!print.canBuy}
                                    onChange={() => setPicked(print.label)}
                                    className="size-4 shrink-0 accent-primary outline-none"
                                />
                                <span className="grow">{print.label}</span>
                                <span
                                    className={cn(
                                        print.canBuy && !print.soldOut
                                            ? 'font-semibold'
                                            : 'text-small',
                                    )}
                                >
                                    {print.soldOut ? 'Sold out' : print.price}
                                </span>
                            </label>
                        ))}
                    </fieldset>
                    <p data-test="print-chosen" className="text-body">
                        <span className="text-muted-foreground">
                            {chosen.label} print:
                        </span>{' '}
                        <span className="text-lead font-semibold">
                            {chosen.price}
                        </span>{' '}
                        <span className="text-small text-muted-foreground">
                            each
                        </span>
                    </p>
                    <AddToCart
                        href={href}
                        piece={piece}
                        print={chosen.label}
                        quantityMax={quantityMax}
                        quantityError={quantityError}
                        what={`the ${chosen.label} print of ${title}`}
                    />
                </section>
            </CollapsibleContent>
        </Collapsible>
    );
}
