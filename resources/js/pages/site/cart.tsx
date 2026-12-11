import { router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { ArtworkImage } from '@/components/site/artwork-image';
import { BusyLabel } from '@/components/site/busy-label';
import { InlineConfirm } from '@/components/site/inline-confirm';
import { NoteField, noteLength } from '@/components/site/note-field';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { useIsLeavingPage, useOwnPage } from '@/motion';
import type { CartLine, PublicLink, PublicPageProps } from '@/types';

type CartProps = PublicPageProps & {
    lines: CartLine[];
    totals: {
        subtotal: string;
        shipping: string;
        total: string;
        /** The payment page works the tax out and adds it: this total is before tax. */
        taxAtPayment?: boolean;
    } | null;
    checkout: {
        href: string;
        /** Posted back exactly as given; nothing in it is ever used as a price. */
        form: Record<string, unknown>;
        /** A line cannot be ordered as it stands. */
        blocked: boolean;
        /** The last press could not open the payment page. */
        retry: boolean;
    } | null;
    /** Said once: what changed, or why checkout did not start. */
    notices: string[];
    /** The order she started paying for and has not paid. */
    waiting: { href: string; same: boolean; cancelHref: string } | null;
    policies: PublicLink[];
    galleryHref: string;
};

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

/** What she has typed on a line and not yet saved; nothing where it is as the cart has it. */
type Draft = { quantity?: string; note?: string };

/** How a line is named in a sentence: its title, and which of two with one title. */
function nameOf(line: CartLine, lines: CartLine[]): string {
    const shared = lines.some(
        (other) => other !== line && other.title === line.title,
    );

    return `“${line.title}”${shared && line.detail ? ` (${line.detail})` : ''}`;
}

/** "a", "a and b", "a, b and c". */
function listed(parts: string[]): string {
    return parts.length < 2
        ? parts.join('')
        : `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`;
}

/**
 * The cart (App\Http\Controllers\Shop\CartController). Everything shown
 * was read from the server for this view: the browser holds no price and
 * sets none. Changing how many, removing a line and "Check out" are
 * ordinary form posts; the page stays where it is and the answer arrives
 * with its props.
 *
 * "Check out" sends nothing she typed: it orders the cart as the server
 * has it. So while a number or a note on this page differs from the saved
 * one, the button waits and says what to save first, and she never pays
 * for something other than what she sees. What she typed is kept here, in
 * the page, until the server has answered for it.
 */
export default function Cart({
    lines,
    totals,
    checkout,
    notices,
    waiting,
    policies,
    galleryHref,
}: CartProps) {
    const errors = useOwnPage().props.errors as
        | Record<string, string>
        | undefined;
    const leaving = useIsLeavingPage();
    const id = useId();
    // Which press is on its way; its button says so.
    const [pending, setPending] = useState<string | null>(null);
    const busy = pending !== null;
    const [drafts, setDrafts] = useState<Record<string, Draft>>({});
    // The last change the server took, said beside its field.
    const [taken, setTaken] = useState<{
        line: string;
        what: 'quantity' | 'note';
    } | null>(null);
    const [cancelling, setCancelling] = useState(false);
    const alert = useRef<HTMLDivElement>(null);

    // What the server has to say is said where a screen reader hears it
    // and a keyboard finds it, each time it arrives.
    useEffect(() => {
        if (notices.length > 0) {
            alert.current?.focus();
        }
    }, [notices]);

    const send = (
        press: string,
        method: 'post' | 'patch' | 'put' | 'delete',
        href: string,
        data: Record<string, unknown> = {},
        answered: { taken?: () => void; refused?: () => void } = {},
    ) => {
        if (busy || leaving) {
            return;
        }

        router.visit(href, {
            method,
            // The form as given, nested as it is.
            data: data as never,
            preserveScroll: true,
            preserveState: true,
            onStart: () => setPending(press),
            onFinish: () => setPending(null),
            onSuccess: answered.taken,
            onError: answered.refused,
        });
    };

    const draft = (line: string, change: Draft) => {
        setDrafts((all) => ({ ...all, [line]: { ...all[line], ...change } }));
        setTaken(null);
    };

    // The server has answered for this field: what it says stands.
    const settle = (line: string, what: 'quantity' | 'note') =>
        setDrafts((all) => ({
            ...all,
            [line]: { ...all[line], [what]: undefined },
        }));

    const shown = lines.map((line) => {
        const typed = drafts[line.line] ?? {};
        const quantity = typed.quantity ?? String(line.quantity);
        const note = typed.note ?? line.note ?? '';

        return {
            line,
            quantity,
            note,
            unsaved: {
                quantity:
                    line.updateHref !== undefined &&
                    quantity.trim() !== String(line.quantity),
                note:
                    line.noteForm !== undefined &&
                    note.trim() !== (line.note ?? '').trim(),
            },
        };
    });

    // What must be saved before "Check out", in the cart's order.
    const unsaved = shown.flatMap(({ line, unsaved: changed }) => [
        ...(changed.quantity ? [`how many of ${nameOf(line, lines)}`] : []),
        ...(changed.note ? [`your note for ${nameOf(line, lines)}`] : []),
    ]);
    const saveWith = listed([
        ...(shown.some((each) => each.unsaved.quantity) ? ['“Update”'] : []),
        ...(shown.some((each) => each.unsaved.note) ? ['“Save note”'] : []),
    ]);

    return (
        <article
            aria-labelledby="page-title"
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
        >
            <h1 id="page-title" className="text-h1 text-balance">
                Your cart
            </h1>

            <div
                ref={alert}
                role="alert"
                tabIndex={-1}
                data-test="cart-notices"
                className={cn(
                    notices.length > 0 &&
                        'flex flex-col gap-2 rounded-tile border border-destructive p-4 text-body font-semibold text-destructive-foreground',
                    focusRing,
                )}
            >
                {notices.map((notice) => (
                    <p key={notice}>{notice}</p>
                ))}
            </div>

            {waiting && (
                <div
                    data-test="cart-waiting"
                    className="flex flex-col gap-4 rounded-tile border border-border bg-card p-4 text-body text-card-foreground"
                >
                    <p>
                        {waiting.same
                            ? 'You started paying for this cart and have not finished. “Check out” takes you back to the payment page.'
                            : 'You started paying for an order and have not finished, and your cart has changed since.'}
                    </p>
                    <div>
                        <Button
                            asChild
                            variant="outline"
                            size="lg"
                            className="h-11"
                        >
                            <SiteLink href={waiting.href}>
                                See that order
                            </SiteLink>
                        </Button>
                    </div>
                    <InlineConfirm
                        test="cart-cancel-order"
                        open={cancelling}
                        onOpenChange={setCancelling}
                        question="Cancel that order? If you have not paid, nothing is charged. Your cart stays as it is."
                        lead="Changed your mind?"
                        ask="Cancel that order"
                        yes="Yes, cancel it"
                        no="Keep the order"
                        busy={busy}
                        working="Cancelling…"
                        doing={pending === 'cancel'}
                        onYes={() =>
                            send(
                                'cancel',
                                'post',
                                waiting.cancelHref,
                                { from: 'cart' },
                                {
                                    taken: () => setCancelling(false),
                                    refused: () => setCancelling(false),
                                },
                            )
                        }
                    />
                </div>
            )}

            {lines.length === 0 ? (
                <div className="flex flex-col gap-4">
                    <p className="text-lead text-muted-foreground">
                        Your cart is empty.
                    </p>
                    <MoreLink href={galleryHref}>Go to the gallery</MoreLink>
                </div>
            ) : (
                <>
                    <ul className="flex flex-col border-t border-border">
                        {shown.map(
                            ({ line, quantity, note, unsaved: changed }) => (
                                <Line
                                    key={line.line}
                                    line={line}
                                    quantity={quantity}
                                    note={note}
                                    unsaved={changed}
                                    taken={
                                        taken?.line === line.line
                                            ? taken.what
                                            : undefined
                                    }
                                    error={errors?.[`quantity.${line.line}`]}
                                    noteError={errors?.[`note.${line.line}`]}
                                    busy={busy}
                                    pending={
                                        pending?.endsWith(`:${line.line}`)
                                            ? pending.split(':')[0]
                                            : undefined
                                    }
                                    onQuantity={(value) =>
                                        draft(line.line, { quantity: value })
                                    }
                                    onNote={(value) =>
                                        draft(line.line, { note: value })
                                    }
                                    onSaveNote={() =>
                                        line.noteForm &&
                                        send(
                                            `note:${line.line}`,
                                            'put',
                                            line.noteForm.href,
                                            { note },
                                            {
                                                // Refused: what she wrote stays
                                                // in its box, still unsaved.
                                                taken: () => {
                                                    settle(line.line, 'note');
                                                    setTaken({
                                                        line: line.line,
                                                        what: 'note',
                                                    });
                                                },
                                            },
                                        )
                                    }
                                    onUpdate={() =>
                                        line.updateHref &&
                                        send(
                                            `update:${line.line}`,
                                            'patch',
                                            line.updateHref,
                                            { quantity: quantity.trim() },
                                            {
                                                taken: () => {
                                                    settle(
                                                        line.line,
                                                        'quantity',
                                                    );
                                                    setTaken({
                                                        line: line.line,
                                                        what: 'quantity',
                                                    });
                                                },
                                                // Refused: the field goes back
                                                // to what the cart holds, with
                                                // the reason beside it.
                                                refused: () =>
                                                    settle(
                                                        line.line,
                                                        'quantity',
                                                    ),
                                            },
                                        )
                                    }
                                    onRemove={() =>
                                        line.removeHref &&
                                        send(
                                            `remove:${line.line}`,
                                            'delete',
                                            line.removeHref,
                                        )
                                    }
                                />
                            ),
                        )}
                    </ul>

                    {totals && (
                        <dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-2 text-body">
                            <dt className="text-muted-foreground">Subtotal</dt>
                            <dd className="text-right">{totals.subtotal}</dd>
                            <dt className="text-muted-foreground">Shipping</dt>
                            <dd className="text-right">{totals.shipping}</dd>
                            <dt className="border-t border-border pt-2 font-semibold">
                                {totals.taxAtPayment
                                    ? 'Total before tax'
                                    : 'Total'}
                            </dt>
                            <dd
                                data-test="cart-total"
                                className="border-t border-border pt-2 text-right font-semibold"
                            >
                                {totals.total}
                            </dd>
                        </dl>
                    )}

                    <p className="text-small text-muted-foreground">
                        Orders are sent to addresses in the United States. You
                        give your address and pay on the next page.
                        {totals?.taxAtPayment
                            ? ' Any tax that applies is added and shown there, before you pay.'
                            : ''}
                    </p>

                    {policies.length > 0 && (
                        <ul
                            aria-label="Shop policies"
                            className="flex flex-wrap gap-x-6 gap-y-1 text-small"
                        >
                            {policies.map((policy) => (
                                <li key={policy.href}>
                                    <SiteLink
                                        href={policy.href}
                                        className={linkStyle}
                                    >
                                        {policy.label}
                                    </SiteLink>
                                </li>
                            ))}
                        </ul>
                    )}

                    {checkout && (
                        <div className="flex flex-col">
                            <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                                <Button
                                    type="button"
                                    size="lg"
                                    disabled={
                                        busy ||
                                        checkout.blocked ||
                                        unsaved.length > 0
                                    }
                                    aria-describedby={`${id}-before-checkout`}
                                    onClick={() =>
                                        unsaved.length === 0 &&
                                        send(
                                            'checkout',
                                            'post',
                                            checkout.href,
                                            checkout.form,
                                        )
                                    }
                                    className="text-small tracking-caps uppercase"
                                >
                                    <BusyLabel
                                        busy={pending === 'checkout'}
                                        working={
                                            checkout.retry
                                                ? 'Trying again…'
                                                : 'Checking out…'
                                        }
                                    >
                                        {checkout.retry
                                            ? 'Try again'
                                            : 'Check out'}
                                    </BusyLabel>
                                </Button>
                                <MoreLink href={galleryHref} plain>
                                    Keep looking
                                </MoreLink>
                            </div>
                            <div id={`${id}-before-checkout`}>
                                {checkout.blocked && (
                                    <p className="mt-3 text-small text-muted-foreground">
                                        Something in your cart cannot be ordered
                                        as it stands. Change or remove it to
                                        check out.
                                    </p>
                                )}
                                {/* Always on the page, so that it is read out when its words arrive. */}
                                <p
                                    role="status"
                                    data-test="cart-unsaved"
                                    className="text-body not-empty:mt-3"
                                >
                                    {unsaved.length > 0
                                        ? `You changed ${listed(unsaved)} and have not saved ${unsaved.length > 1 ? 'them' : 'it'}. Press ${saveWith} first, so that you order what you see on this page.`
                                        : ''}
                                </p>
                            </div>
                        </div>
                    )}
                </>
            )}
        </article>
    );
}

Cart.layout = publicPage();

function Line({
    line,
    quantity,
    note,
    unsaved,
    taken,
    error,
    noteError,
    busy,
    pending,
    onQuantity,
    onNote,
    onUpdate,
    onSaveNote,
    onRemove,
}: {
    line: CartLine;
    /** What the fields show: what she typed, or what the cart holds. */
    quantity: string;
    note: string;
    /** Which of them differ from what the cart holds. */
    unsaved: { quantity: boolean; note: boolean };
    /** Which of them the server has just taken. */
    taken?: 'quantity' | 'note';
    error?: string;
    /** Why the note she sent was not taken. */
    noteError?: string;
    busy: boolean;
    /** Which of this line's presses is on its way: update, note or remove. */
    pending?: string;
    onQuantity: (quantity: string) => void;
    onNote: (note: string) => void;
    onUpdate: () => void;
    onSaveNote: () => void;
    onRemove: () => void;
}) {
    const id = useId();
    const tooLong =
        line.noteForm !== undefined && noteLength(note) > line.noteForm.max;
    // Said at the field: the server's refusal, and a number the shop
    // cannot send (fewer left than the cart holds).
    const atQuantity = line.problemAtQuantity ? line.problem : undefined;
    const described = [
        error ? `${id}-error` : null,
        atQuantity ? `${id}-problem` : null,
    ]
        .filter(Boolean)
        .join(' ');

    const saveNote = (event: FormEvent) => {
        event.preventDefault();

        if (!tooLong) {
            onSaveNote();
        }
    };

    const update = (event: FormEvent) => {
        event.preventDefault();
        onUpdate();
    };

    return (
        <li
            data-test="cart-line"
            className="flex gap-4 border-b border-border py-5 sm:gap-5"
        >
            <div className="flex size-20 shrink-0 items-center justify-center sm:size-24">
                {line.image && (
                    <ArtworkImage
                        image={{ ...line.image, sizes: '96px' }}
                        fit="contain"
                    />
                )}
            </div>

            <div className="flex min-w-0 flex-1 flex-col gap-2">
                {/* The price keeps one place: a column of its own at the right. */}
                <div className="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-4">
                    <h2 className="text-body font-semibold wrap-anywhere">
                        {line.href ? (
                            <SiteLink
                                href={line.href}
                                className={cn(
                                    'underline-offset-4 hover:underline',
                                    focusRing,
                                )}
                            >
                                {line.title}
                            </SiteLink>
                        ) : (
                            line.title
                        )}
                    </h2>
                    {line.total && (
                        <p
                            data-test="cart-line-total"
                            className="text-right text-body font-semibold whitespace-nowrap tabular-nums"
                        >
                            {line.total}
                        </p>
                    )}
                </div>

                {(line.detail || line.unitPrice) && (
                    <p className="text-small text-muted-foreground">
                        {[
                            line.detail,
                            line.unitPrice && line.quantity > 1
                                ? `${line.unitPrice} each`
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                )}

                {line.noteForm ? (
                    <form
                        noValidate
                        onSubmit={saveNote}
                        data-test="cart-note-form"
                        className="flex flex-col items-start gap-2"
                    >
                        <div className="w-full">
                            <NoteField
                                id={`${id}-note`}
                                prompt={line.noteForm.prompt}
                                about={line.title}
                                value={note}
                                onChange={onNote}
                                max={line.noteForm.max}
                                error={noteError}
                                rows={2}
                            />
                        </div>
                        <div className="flex flex-wrap items-center gap-3">
                            <Button
                                type="submit"
                                variant="outline"
                                size="lg"
                                disabled={busy || tooLong || !unsaved.note}
                                className="h-11"
                            >
                                <BusyLabel
                                    busy={pending === 'note'}
                                    working="Saving…"
                                >
                                    Save note
                                    <span className="sr-only">
                                        {' '}
                                        for {line.title}
                                    </span>
                                </BusyLabel>
                            </Button>
                            <p
                                role="status"
                                data-test="cart-note-status"
                                className="text-small"
                            >
                                {unsaved.note
                                    ? 'Not saved yet.'
                                    : taken === 'note' && !noteError
                                      ? (line.note ?? '') === ''
                                          ? 'Your note was taken out.'
                                          : 'Your note is saved.'
                                      : ''}
                            </p>
                        </div>
                    </form>
                ) : (
                    line.note && (
                        <p className="text-small wrap-anywhere whitespace-pre-line text-muted-foreground">
                            {line.note}
                        </p>
                    )
                )}

                {line.problem && !atQuantity && (
                    <p
                        data-test="cart-line-problem"
                        className="text-body font-semibold text-destructive-foreground"
                    >
                        {line.problem}
                    </p>
                )}

                <div>
                    <div className="flex flex-wrap items-end gap-x-4 gap-y-2">
                        {line.updateHref && (
                            <form
                                noValidate
                                onSubmit={update}
                                className="flex items-end gap-2"
                            >
                                <div className="grid gap-1">
                                    <Label htmlFor={id} className="text-small">
                                        How many
                                        <span className="sr-only">
                                            {' '}
                                            of {line.title}, {line.detail}
                                        </span>
                                    </Label>
                                    <Input
                                        id={id}
                                        name="quantity"
                                        type="number"
                                        inputMode="numeric"
                                        min={1}
                                        max={line.quantityMax}
                                        value={quantity}
                                        onChange={(event) =>
                                            onQuantity(event.target.value)
                                        }
                                        aria-invalid={
                                            error || atQuantity
                                                ? true
                                                : undefined
                                        }
                                        aria-describedby={
                                            described || undefined
                                        }
                                        className="h-11 w-20 bg-background text-body md:text-body"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="lg"
                                    disabled={busy}
                                    className="h-11"
                                >
                                    <BusyLabel
                                        busy={pending === 'update'}
                                        working="Updating…"
                                    >
                                        Update
                                    </BusyLabel>
                                </Button>
                            </form>
                        )}
                        {line.removeHref && (
                            <button
                                type="button"
                                onClick={onRemove}
                                disabled={busy}
                                className={cn(
                                    'h-11 cursor-pointer text-small text-link underline-offset-4 hover:underline disabled:opacity-50',
                                    focusRing,
                                )}
                            >
                                {pending === 'remove' ? 'Removing…' : 'Remove'}
                                <span className="sr-only">
                                    {' '}
                                    {line.title}
                                    {line.detail ? `, ${line.detail}` : ''}
                                </span>
                            </button>
                        )}
                    </div>
                    {line.updateHref && (
                        // Whether the number in the box is the number in
                        // the cart. Always on the page, so that it is
                        // read out when its words arrive.
                        <p
                            role="status"
                            data-test="cart-quantity-status"
                            className="text-small not-empty:mt-2"
                        >
                            {unsaved.quantity
                                ? 'Not saved yet. Press “Update” to save it.'
                                : taken === 'quantity' && !error
                                  ? `Your cart now has ${line.quantity}.`
                                  : ''}
                        </p>
                    )}
                </div>

                {error && (
                    <p
                        id={`${id}-error`}
                        role="alert"
                        data-test="cart-quantity-error"
                        className="text-body font-semibold text-destructive-foreground"
                    >
                        {error}
                    </p>
                )}

                {atQuantity && (
                    <p
                        id={`${id}-problem`}
                        data-test="cart-line-problem"
                        className="text-body font-semibold text-destructive-foreground"
                    >
                        {atQuantity}
                    </p>
                )}
            </div>
        </li>
    );
}
