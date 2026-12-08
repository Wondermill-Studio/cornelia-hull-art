import { router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { ArtworkImage } from '@/components/site/artwork-image';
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
    totals: { subtotal: string; shipping: string; total: string } | null;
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

/**
 * The cart (App\Http\Controllers\Shop\CartController). Everything shown
 * was read from the server for this view: the browser holds no price and
 * sets none. Changing how many, removing a line and "Check out" are
 * ordinary form posts; the page stays where it is and the answer arrives
 * with its props.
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
    const [busy, setBusy] = useState(false);
    const alert = useRef<HTMLDivElement>(null);

    // What the server has to say is said where a screen reader hears it
    // and a keyboard finds it, each time it arrives.
    useEffect(() => {
        if (notices.length > 0) {
            alert.current?.focus();
        }
    }, [notices]);

    const send = (
        method: 'post' | 'patch' | 'put' | 'delete',
        href: string,
        data: Record<string, unknown> = {},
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
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    };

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
                <p
                    data-test="cart-waiting"
                    className="rounded-tile border border-border bg-card p-4 text-body text-card-foreground"
                >
                    {waiting.same
                        ? 'You started paying for this cart and have not finished. “Check out” takes you back to the payment page. '
                        : 'You started paying for an order and have not finished, and your cart has changed since. '}
                    <SiteLink
                        href={waiting.href}
                        className={cn(linkStyle, 'underline')}
                    >
                        See that order
                    </SiteLink>
                    {' · '}
                    <button
                        type="button"
                        data-test="cart-cancel-order"
                        disabled={busy}
                        onClick={() =>
                            send('post', waiting.cancelHref, { from: 'cart' })
                        }
                        className={cn(linkStyle, 'cursor-pointer underline')}
                    >
                        Cancel that order
                    </button>
                </p>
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
                        {lines.map((line) => (
                            <Line
                                key={line.line}
                                line={line}
                                error={errors?.[`quantity.${line.line}`]}
                                noteError={errors?.[`note.${line.line}`]}
                                busy={busy}
                                onNote={(note) =>
                                    line.noteForm &&
                                    send('put', line.noteForm.href, { note })
                                }
                                onUpdate={(quantity) =>
                                    line.updateHref &&
                                    send('patch', line.updateHref, { quantity })
                                }
                                onRemove={() =>
                                    line.removeHref &&
                                    send('delete', line.removeHref)
                                }
                            />
                        ))}
                    </ul>

                    {totals && (
                        <dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-2 text-body">
                            <dt className="text-muted-foreground">Subtotal</dt>
                            <dd className="text-right">{totals.subtotal}</dd>
                            <dt className="text-muted-foreground">Shipping</dt>
                            <dd className="text-right">{totals.shipping}</dd>
                            <dt className="border-t border-border pt-2 font-semibold">
                                Total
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
                        <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                            <Button
                                type="button"
                                size="lg"
                                disabled={busy || checkout.blocked}
                                onClick={() =>
                                    send('post', checkout.href, checkout.form)
                                }
                                className="text-small tracking-caps uppercase"
                            >
                                {checkout.retry ? 'Try again' : 'Check out'}
                            </Button>
                            <MoreLink href={galleryHref} plain>
                                Keep looking
                            </MoreLink>
                            {checkout.blocked && (
                                <p className="basis-full text-small text-muted-foreground">
                                    Something in your cart cannot be ordered as
                                    it stands. Change or remove it to check out.
                                </p>
                            )}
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
    error,
    noteError,
    busy,
    onUpdate,
    onNote,
    onRemove,
}: {
    line: CartLine;
    error?: string;
    /** Why the note she sent was not taken. */
    noteError?: string;
    busy: boolean;
    onUpdate: (quantity: string) => void;
    onNote: (note: string) => void;
    onRemove: () => void;
}) {
    const id = useId();
    const [quantity, setQuantity] = useState(String(line.quantity));
    const [shown, setShown] = useState(line.quantity);

    // The server's answer is what stands: after a change, show its number.
    if (shown !== line.quantity) {
        setShown(line.quantity);
        setQuantity(String(line.quantity));
    }

    // The note as she is writing it; the server's is what stands once
    // it has taken one.
    const [note, setNote] = useState(line.note ?? '');
    const [storedNote, setStoredNote] = useState(line.note ?? '');
    const [noteSaved, setNoteSaved] = useState(false);

    if (storedNote !== (line.note ?? '')) {
        setStoredNote(line.note ?? '');
        setNote(line.note ?? '');
        setNoteSaved(true);
    }

    const tooLong =
        line.noteForm !== undefined && noteLength(note) > line.noteForm.max;

    const saveNote = (event: FormEvent) => {
        event.preventDefault();
        setNoteSaved(false);

        if (!tooLong) {
            onNote(note);
        }
    };

    const update = (event: FormEvent) => {
        event.preventDefault();
        onUpdate(quantity.trim());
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
                <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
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
                        <p className="text-body font-semibold">{line.total}</p>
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
                                onChange={(value) => {
                                    setNote(value);
                                    setNoteSaved(false);
                                }}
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
                                disabled={
                                    busy ||
                                    tooLong ||
                                    note.trim() === storedNote.trim()
                                }
                                className="h-11"
                            >
                                Save note
                                <span className="sr-only">
                                    {' '}
                                    for {line.title}
                                </span>
                            </Button>
                            <p role="status" className="text-small">
                                {noteSaved && !noteError
                                    ? storedNote === ''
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

                {line.problem && (
                    <p
                        data-test="cart-line-problem"
                        className="text-body font-semibold text-destructive-foreground"
                    >
                        {line.problem}
                    </p>
                )}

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
                                        setQuantity(event.target.value)
                                    }
                                    aria-invalid={error ? true : undefined}
                                    aria-describedby={
                                        error ? `${id}-error` : undefined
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
                                Update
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
                            Remove
                            <span className="sr-only">
                                {' '}
                                {line.title}
                                {line.detail ? `, ${line.detail}` : ''}
                            </span>
                        </button>
                    )}
                </div>

                {error && (
                    <p
                        id={`${id}-error`}
                        role="alert"
                        className="text-body font-semibold text-destructive-foreground"
                    >
                        {error}
                    </p>
                )}
            </div>
        </li>
    );
}
