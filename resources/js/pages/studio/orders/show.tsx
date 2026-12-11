import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Check,
    Copy,
    ImageIcon,
    Mail,
    Package,
    RefreshCw,
    Save,
} from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { ConfirmDialog, Field, PageHeader } from '@/components/studio';
import { OrderStatusLabel } from '@/components/studio/orders/order-status';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { ANSWER_AT_TOP, useActionAnswer } from '@/hooks/use-action-answer';
import { useClipboard } from '@/hooks/use-clipboard';
import { friendlyDate, friendlyDateInSentence } from '@/lib/friendly-date';
import { submission } from '@/lib/submission';
import { cn } from '@/lib/utils';
import {
    cancel,
    check,
    end,
    index,
    note as saveNoteRoute,
    send,
    settle,
    unsend,
} from '@/routes/studio/orders';
import { decline, putBack, undecline } from '@/routes/studio/orders/items';
import type { OrderDetail, OrderLine } from '@/types';

type Props = {
    order: OrderDetail;
    limits: {
        note: number;
        settled: number;
        reason: number;
        carrier: number;
        tracking: number;
    };
};

type Errors = Record<string, string>;

const linkClass =
    'rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring';

const NOT_CONFIRMED =
    'The studio could not confirm that was done. Look at the order below, and try again if it has not changed.';

function Section({
    id,
    title,
    children,
    className,
}: {
    id: string;
    title: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section aria-labelledby={id} className={cn('grid gap-4', className)}>
            <h2 id={id} className="text-2xl font-semibold">
                {title}
            </h2>
            {children}
        </section>
    );
}

/** A tick box with its words, big enough to press. */
function Tick({
    id,
    checked,
    onChange,
    children,
}: {
    id: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    children: ReactNode;
}) {
    return (
        <div className="flex min-h-11 items-center gap-3">
            <Checkbox
                id={id}
                checked={checked}
                className="size-5"
                onCheckedChange={(value) => onChange(value === true)}
            />
            <label htmlFor={id} className="text-base wrap-anywhere">
                {children}
            </label>
        </div>
    );
}

/** An item as the "Mark as sent" tick boxes name it: “Heron at Dusk” (Print, A4, 2 copies). */
function named(line: OrderLine): string {
    return `“${line.title}” (${line.detail}${line.quantity > 1 ? `, ${line.quantity} copies` : ''})`;
}

/**
 * What "This will not be sent" means for the money, with the amount the
 * server worked out (OrderStatus::owedCentsIfDeclined).
 */
function refundWords(line: OrderLine): string {
    if (line.owedIfDeclined === null) {
        return `No money moves here. It cost ${line.total}, and what has already been refunded covers that. Write to the buyer yourself.`;
    }

    return line.owedIfDeclined === line.total
        ? `No money moves here: refund ${line.total} for it at the payment provider, and write to the buyer yourself.`
        : `No money moves here. It cost ${line.total}; counting what else will not be sent and what has been refunded, ${line.owedIfDeclined} is then still to refund at the payment provider. Write to the buyer yourself.`;
}

/**
 * One order, with everything that can be done to it: what was ordered and
 * where each item stands, who bought it and where it goes, "Mark as
 * sent", the private note, and the order's history in sentences. When the
 * order needs a person, the explanation comes first. Nothing here moves
 * money: refunds are made at the payment provider and shown here once the
 * provider confirms them.
 *
 * The answer to an action is shown where its button is, not at the top of
 * a long page (useActionAnswer): each action names the places, nearest
 * first, and the first one the page still has is used.
 */
export default function OrderShow({ order, limits }: Props) {
    const answer = usePage().flash?.orderAnswer;
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const [refusal, setRefusal] = useState<string | null>(null);
    const [copied, copy] = useClipboard();

    const sendable = order.lines.filter((line) => line.canSend);
    const [chosen, setChosen] = useState<number[]>(
        sendable.map((line) => line.id),
    );
    const [carrier, setCarrier] = useState('');
    const [tracking, setTracking] = useState('');
    const [tellBuyer, setTellBuyer] = useState(true);
    const [settledNote, setSettledNote] = useState('');
    const [reason, setReason] = useState('');
    const [understood, setUnderstood] = useState(false);
    const [note, setNote] = useState(order.note);

    const paymentShown =
        order.can.check ||
        order.can.cancel ||
        order.can.end ||
        order.cannotCancel !== null;
    // Where an answer can be shown on the page as it now stands.
    const places = new Set<string>([
        'note',
        ...order.lines.map((line) => `line:${line.id}`),
        ...order.shipments.map((parcel) => `parcel:${parcel.id}`),
        ...(order.can.send ? ['send'] : []),
        ...(order.shipments.length > 0 ? ['parcels'] : []),
        ...(order.can.check ? ['check'] : []),
        ...(order.can.cancel ? ['cancel'] : []),
        ...(order.can.end ? ['end'] : []),
        ...(paymentShown ? ['payment'] : []),
    ]);
    const answers = useActionAnswer((place) => places.has(place));

    /**
     * Every action: sent, answered on this page in the server's words,
     * at the first of `at` that the page still has. What it returns
     * settles when the server has answered, whatever the answer: a
     * question that was asked first waits with it (ConfirmDialog), then
     * goes, and the answer or the refused field takes the focus.
     */
    const act = (
        at: string[],
        method: 'post' | 'put' | 'delete',
        url: string,
        data: Record<string, unknown> = {},
        done?: () => void,
    ) => {
        const sent = submission();

        return new Promise<void>((finished) =>
            router.visit(url, {
                method,
                data: data as never,
                headers: sent.headers,
                preserveScroll: true,
                // As router.post() does by itself: what she typed and what
                // was refused stay on the page.
                preserveState: true,
                onStart: () => {
                    setBusy(true);
                    setErrors({});
                    setRefusal(null);
                },
                onFinish: () => {
                    setBusy(false);
                    finished();
                },
                onError: (found) => {
                    setErrors(found as Errors);
                    answers.refused();
                },
                onSuccess: (page) => {
                    answers.answered(at);

                    if (!sent.confirmed()) {
                        setRefusal(NOT_CONFIRMED);

                        return;
                    }

                    const now = (page.props as unknown as Props).order;
                    setChosen(
                        now.lines
                            .filter((line) => line.canSend)
                            .map((line) => line.id),
                    );
                    setNote(now.note);
                    done?.();
                },
            }),
        );
    };

    const markSent = (event: FormEvent) => {
        event.preventDefault();
        void act(
            ['send', 'parcels'],
            'post',
            send.url(order.id),
            {
                items: chosen,
                carrier: carrier.trim() || null,
                tracking: tracking.trim() || null,
                tell_buyer: tellBuyer,
            },
            () => {
                setCarrier('');
                setTracking('');
            },
        );
    };

    const mailto = order.buyer.email
        ? `mailto:${encodeURIComponent(order.buyer.email)}?subject=${encodeURIComponent(`Your order ${order.number}`)}`
        : null;

    /** What came of the last action, drawn at `place` when that is where it belongs. */
    const said = (place: string) =>
        answers.place === place &&
        (answer || refusal) && (
            <div
                ref={answers.ref}
                tabIndex={-1}
                data-test="action-answer"
                data-place={place}
                className="grid scroll-mt-24 scroll-mb-6 gap-3 rounded-xl outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                {answer && (
                    <p
                        role="status"
                        data-test="order-answer"
                        data-type={answer.type}
                        className={cn(
                            'rounded-xl border-2 bg-card p-4 text-lg text-card-foreground',
                            answer.type === 'warning'
                                ? 'border-foreground font-semibold'
                                : 'border-border',
                        )}
                    >
                        {answer.message}
                    </p>
                )}

                {refusal && (
                    <p
                        role="alert"
                        className="text-base font-medium text-destructive-foreground"
                    >
                        {refusal}
                    </p>
                )}
            </div>
        );

    const lineActions = (line: OrderLine) => (
        <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
            {line.canDecline && (
                <ConfirmDialog
                    trigger={
                        <Button type="button" variant="outline" size="lg">
                            {line.toMake
                                ? 'This will not be made…'
                                : 'This will not be sent…'}
                        </Button>
                    }
                    title={
                        line.toMake
                            ? `Say that ${named(line)} will not be made?`
                            : `Say that ${named(line)} will not be sent?`
                    }
                    description={
                        line.toMake
                            ? `Use this when you will not make this item, for example because of what the buyer asked for in their note. The rest of the order is not affected. ${refundWords(line)} You can take this back until the refund is made.`
                            : `Use this when you cannot send this item after all. The rest of the order is not affected. ${refundWords(line)} You can take this back until the refund is made.`
                    }
                    confirmLabel={
                        line.toMake
                            ? 'It will not be made'
                            : 'It will not be sent'
                    }
                    processing={busy}
                    onConfirm={() =>
                        act(
                            [`line:${line.id}`],
                            'post',
                            decline.url([order.id, line.id]),
                        )
                    }
                />
            )}
            {line.canUndecline && (
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    disabled={busy}
                    onClick={() =>
                        act(
                            [`line:${line.id}`],
                            'post',
                            undecline.url([order.id, line.id]),
                        )
                    }
                >
                    {line.toMake
                        ? 'It will be made after all'
                        : 'It will be sent after all'}
                </Button>
            )}
            {line.canPutBack && (
                <ConfirmDialog
                    trigger={
                        <Button type="button" variant="outline" size="lg">
                            Put this back on sale…
                        </Button>
                    }
                    title={`Put ${named(line)} back on sale?`}
                    description="Do this only when the piece is with you and can be sold again: after a refund it stays marked as sold until you say so. It can then be bought by someone else."
                    confirmLabel="Put it back on sale"
                    processing={busy}
                    onConfirm={() =>
                        act(
                            [`line:${line.id}`],
                            'post',
                            putBack.url([order.id, line.id]),
                        )
                    }
                />
            )}
        </div>
    );

    return (
        <>
            <Head title={`Order ${order.number}`} />

            <p className="mb-4">
                <Link href={index()} className={linkClass}>
                    <ArrowLeft
                        aria-hidden="true"
                        className="mr-1 inline size-4 align-[-0.125em]"
                    />
                    All orders
                </Link>
            </p>

            <PageHeader
                title={`Order ${order.number}`}
                description={
                    <>
                        Placed{' '}
                        <time dateTime={order.at}>
                            {friendlyDateInSentence(order.at)}
                        </time>
                        .
                    </>
                }
                action={<OrderStatusLabel status={order.status} />}
            />

            <div ref={answers.root} className="grid max-w-3xl gap-10">
                <div className="grid gap-3">
                    <p data-test="order-next" className="text-lg font-semibold">
                        {order.status.next}
                    </p>
                    <p
                        data-test="order-standing"
                        className="text-base text-muted-foreground"
                    >
                        {order.payment} {order.sending}
                    </p>
                    {order.request && (
                        <p className="text-base">
                            This order pays for a quote you sent.{' '}
                            <Link
                                href={order.request.url}
                                data-test="order-request"
                                className={linkClass}
                            >
                                Open the request: {order.request.title}
                            </Link>
                        </p>
                    )}

                    {said(ANSWER_AT_TOP)}
                </div>

                {order.attention && (
                    <section
                        aria-labelledby="order-attention"
                        data-test="order-attention"
                        className="grid gap-4 rounded-xl border-2 border-foreground bg-card p-5 text-card-foreground"
                    >
                        <h2
                            id="order-attention"
                            className="text-2xl font-semibold"
                        >
                            Needs your attention: {order.attention.label}
                        </h2>
                        <div className="grid gap-1">
                            <h3 className="text-lg font-semibold">
                                What happened
                            </h3>
                            <p className="text-lg">
                                {order.attention.happened}
                            </p>
                        </div>
                        <div className="grid gap-1">
                            <h3 className="text-lg font-semibold">
                                What the site did
                            </h3>
                            <p className="text-lg">{order.attention.siteDid}</p>
                        </div>
                        <div className="grid gap-1">
                            <h3 className="text-lg font-semibold">
                                What to do
                            </h3>
                            <ol className="grid list-decimal gap-2 pl-6 text-lg">
                                {order.attention.steps.map((step) => (
                                    <li key={step}>{step}</li>
                                ))}
                            </ol>
                        </div>
                        {order.attention.recorded && (
                            <p className="text-base text-muted-foreground">
                                What the site noted at the time:{' '}
                                {order.attention.recorded}
                            </p>
                        )}

                        <form
                            className="grid gap-4 border-t border-border pt-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                void act(
                                    [ANSWER_AT_TOP],
                                    'post',
                                    settle.url(order.id),
                                    { done: settledNote },
                                    () => setSettledNote(''),
                                );
                            }}
                        >
                            <Field
                                label="When it is dealt with: what did you do?"
                                hint="A short note, kept in the order’s history. Marking it as settled only takes it off your list; it changes nothing about the payment."
                                error={errors.done}
                                required
                            >
                                <Textarea
                                    name="done"
                                    rows={3}
                                    value={settledNote}
                                    maxLength={limits.settled}
                                    onChange={(event) =>
                                        setSettledNote(event.target.value)
                                    }
                                />
                            </Field>
                            <div>
                                <Button
                                    type="submit"
                                    size="lg"
                                    className="text-base"
                                    disabled={busy}
                                >
                                    <Check aria-hidden="true" />
                                    Mark as settled
                                </Button>
                            </div>
                        </form>
                    </section>
                )}

                <Section id="order-lines" title="What was ordered">
                    <ul className="divide-y divide-border rounded-xl border border-border bg-card text-card-foreground">
                        {order.lines.map((line) => (
                            <li
                                key={line.id}
                                data-test="order-line"
                                className="grid gap-4 p-5 sm:grid-cols-[6rem_1fr]"
                            >
                                <div className="flex size-24 items-center justify-center rounded-lg bg-muted">
                                    {line.image ? (
                                        <img
                                            src={line.image.url}
                                            width={line.image.width}
                                            height={line.image.height}
                                            alt=""
                                            loading="lazy"
                                            className="max-h-full max-w-full object-contain"
                                        />
                                    ) : (
                                        <ImageIcon
                                            aria-hidden="true"
                                            className="size-8 text-muted-foreground"
                                        />
                                    )}
                                </div>
                                <div className="grid min-w-0 gap-2">
                                    <p className="text-lg font-semibold wrap-anywhere">
                                        {line.pieceUrl ? (
                                            <Link
                                                href={line.pieceUrl}
                                                className={linkClass}
                                            >
                                                {line.title}
                                            </Link>
                                        ) : (
                                            line.title
                                        )}
                                    </p>
                                    <p className="text-base wrap-anywhere text-muted-foreground">
                                        {line.detail}
                                        {' · '}
                                        {line.quantity > 1
                                            ? `${line.quantity} at ${line.unitPrice} each: ${line.total}`
                                            : line.total}
                                    </p>
                                    {line.note && (
                                        <p
                                            data-test="order-line-note"
                                            className="text-base wrap-anywhere whitespace-pre-line"
                                        >
                                            The buyer’s note: {line.note}
                                        </p>
                                    )}
                                    {line.agreed && (
                                        <div
                                            data-test="order-line-agreed"
                                            className="grid gap-1 text-base wrap-anywhere whitespace-pre-line"
                                        >
                                            <p>
                                                What you agreed to make:{' '}
                                                {line.agreed.description}
                                            </p>
                                            {line.agreed.conditions && (
                                                <p>
                                                    Your notes to the buyer:{' '}
                                                    {line.agreed.conditions}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                    {line.leadTime && (
                                        <p className="text-base wrap-anywhere text-muted-foreground">
                                            The buyer was told: {line.leadTime}
                                        </p>
                                    )}
                                    <p
                                        data-test="order-line-state"
                                        data-state={line.state.key}
                                        className="text-base font-semibold"
                                    >
                                        {line.state.label}
                                    </p>
                                    {(line.canDecline ||
                                        line.canUndecline ||
                                        line.canPutBack) &&
                                        lineActions(line)}
                                    {said(`line:${line.id}`)}
                                </div>
                            </li>
                        ))}
                    </ul>

                    <dl
                        data-test="order-totals"
                        className="grid max-w-sm grid-cols-[1fr_auto] gap-x-6 gap-y-2 text-lg"
                    >
                        <dt>Items</dt>
                        <dd className="text-right tabular-nums">
                            {order.totals.subtotal}
                        </dd>
                        <dt>Shipping</dt>
                        <dd className="text-right tabular-nums">
                            {order.totals.shipping}
                        </dd>
                        {order.totals.tax && (
                            <>
                                <dt>Tax</dt>
                                <dd className="text-right tabular-nums">
                                    {order.totals.tax}
                                </dd>
                            </>
                        )}
                        <dt className="font-semibold">Total</dt>
                        <dd className="text-right font-semibold tabular-nums">
                            {order.totals.total}
                        </dd>
                        {order.totals.refunded && (
                            <>
                                <dt>Refunded</dt>
                                <dd className="text-right tabular-nums">
                                    {order.totals.refunded}
                                </dd>
                            </>
                        )}
                        {order.totals.owed && (
                            <>
                                <dt>Still to refund</dt>
                                <dd className="text-right tabular-nums">
                                    {order.totals.owed}
                                </dd>
                            </>
                        )}
                    </dl>
                    <p className="text-base text-muted-foreground">
                        Refunds are made at the payment provider, not here. This
                        page shows a refund once the provider confirms it.
                    </p>
                </Section>

                {order.can.send && (
                    <Section id="order-send" title="Mark as sent">
                        <form className="grid gap-5" onSubmit={markSent}>
                            <fieldset
                                className={cn(
                                    'grid gap-1',
                                    errors.items &&
                                        'border-l-4 border-destructive pl-4',
                                )}
                            >
                                <legend className="mb-2 text-base leading-snug font-semibold">
                                    What is in the parcel
                                </legend>
                                {errors.items && (
                                    <p
                                        role="alert"
                                        className="text-base font-medium text-destructive-foreground"
                                    >
                                        {errors.items}
                                    </p>
                                )}
                                {sendable.map((line) => (
                                    <Tick
                                        key={line.id}
                                        id={`send-item-${line.id}`}
                                        checked={chosen.includes(line.id)}
                                        onChange={(checked) =>
                                            setChosen((current) =>
                                                checked
                                                    ? [...current, line.id]
                                                    : current.filter(
                                                          (id) =>
                                                              id !== line.id,
                                                      ),
                                            )
                                        }
                                    >
                                        {line.title} ({line.detail}
                                        {line.quantity > 1
                                            ? `, ${line.quantity} copies`
                                            : ''}
                                        )
                                    </Tick>
                                ))}
                            </fieldset>

                            <div className="grid gap-5 sm:grid-cols-2">
                                <Field
                                    label="Carrier"
                                    optional
                                    hint="Who is carrying it, such as USPS."
                                    error={errors.carrier}
                                >
                                    <Input
                                        name="carrier"
                                        value={carrier}
                                        maxLength={limits.carrier}
                                        autoComplete="off"
                                        className="h-11"
                                        onChange={(event) =>
                                            setCarrier(event.target.value)
                                        }
                                    />
                                </Field>
                                <Field
                                    label="Tracking number"
                                    optional
                                    hint="The buyer is given it exactly as you type it."
                                    error={errors.tracking}
                                >
                                    <Input
                                        name="tracking"
                                        value={tracking}
                                        maxLength={limits.tracking}
                                        autoComplete="off"
                                        className="h-11"
                                        onChange={(event) =>
                                            setTracking(event.target.value)
                                        }
                                    />
                                </Field>
                            </div>

                            <Tick
                                id="send-tell-buyer"
                                checked={tellBuyer}
                                onChange={setTellBuyer}
                            >
                                Email the buyer to say it is on its way
                            </Tick>

                            <div>
                                <Button
                                    type="submit"
                                    size="lg"
                                    className="text-base"
                                    disabled={busy || chosen.length === 0}
                                >
                                    <Package aria-hidden="true" />
                                    Mark as sent
                                </Button>
                            </div>
                        </form>
                        {said('send')}
                    </Section>
                )}

                {order.shipments.length > 0 && (
                    <Section id="order-parcels" title="What has been sent">
                        {said('parcels')}
                        <ul className="grid gap-4">
                            {order.shipments.map((parcel) => (
                                <li
                                    key={parcel.id}
                                    data-test="order-parcel"
                                    className="grid gap-2 rounded-xl border border-border bg-card p-5 text-card-foreground"
                                >
                                    <p className="text-lg font-semibold">
                                        Sent
                                        {parcel.at && (
                                            <>
                                                {' '}
                                                <time dateTime={parcel.at}>
                                                    {friendlyDateInSentence(
                                                        parcel.at,
                                                    )}
                                                </time>
                                            </>
                                        )}
                                        {parcel.by && ` by ${parcel.by}`}
                                    </p>
                                    <ul className="list-disc pl-6 text-base">
                                        {parcel.items.map((item) => (
                                            <li
                                                key={item}
                                                className="wrap-anywhere"
                                            >
                                                {item}
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="text-base wrap-anywhere text-muted-foreground">
                                        {parcel.carrier
                                            ? `Carrier: ${parcel.carrier}. `
                                            : ''}
                                        {parcel.tracking
                                            ? `Tracking number: ${parcel.tracking}. `
                                            : 'No tracking number. '}
                                        {parcel.buyerTold
                                            ? 'The buyer was emailed.'
                                            : 'The buyer was not emailed.'}
                                    </p>
                                    {parcel.canTakeBack && (
                                        <div>
                                            <ConfirmDialog
                                                trigger={
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="lg"
                                                        className="text-base"
                                                    >
                                                        Not sent after all…
                                                    </Button>
                                                }
                                                title="Was this parcel not sent after all?"
                                                description="Use this if you marked it by mistake. What was in it goes back to waiting to be sent, and you can mark it as sent again. An email already sent to the buyer cannot be taken back."
                                                confirmLabel="It was not sent"
                                                processing={busy}
                                                onConfirm={() =>
                                                    act(
                                                        [
                                                            `parcel:${parcel.id}`,
                                                            'send',
                                                            'parcels',
                                                        ],
                                                        'delete',
                                                        unsend.url([
                                                            order.id,
                                                            parcel.id,
                                                        ]),
                                                    )
                                                }
                                            />
                                        </div>
                                    )}
                                    {said(`parcel:${parcel.id}`)}
                                </li>
                            ))}
                        </ul>
                    </Section>
                )}

                <Section id="order-buyer" title="The buyer">
                    {order.buyer.removed ? (
                        <p className="text-lg">
                            The buyer’s name, email address and postal address
                            have been removed from this order.
                        </p>
                    ) : order.buyer.name === null &&
                      order.buyer.email === null ? (
                        <p className="text-lg">
                            Not known yet. The site learns who the buyer is when
                            the order is paid.
                        </p>
                    ) : (
                        <>
                            <dl className="grid gap-x-6 gap-y-3 text-lg sm:grid-cols-[auto_1fr]">
                                <dt className="font-semibold">Name</dt>
                                <dd className="wrap-anywhere">
                                    {order.buyer.name ?? 'Not given'}
                                </dd>
                                <dt className="font-semibold">Email address</dt>
                                <dd
                                    data-test="order-buyer-email"
                                    className="wrap-anywhere"
                                >
                                    {order.buyer.email ?? 'Not given'}
                                </dd>
                                {order.buyer.address && (
                                    <>
                                        <dt className="font-semibold">
                                            Send to
                                        </dt>
                                        <dd>
                                            <address
                                                data-test="order-address"
                                                className="wrap-anywhere whitespace-pre-line not-italic"
                                            >
                                                {order.buyer.address.text}
                                            </address>
                                        </dd>
                                    </>
                                )}
                            </dl>
                            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                                {mailto && (
                                    <Button asChild size="lg" variant="outline">
                                        <a href={mailto}>
                                            <Mail aria-hidden="true" />
                                            Reply by email
                                        </a>
                                    </Button>
                                )}
                                {order.buyer.email && (
                                    <Button
                                        type="button"
                                        size="lg"
                                        variant="outline"
                                        onClick={() =>
                                            copy(order.buyer.email as string)
                                        }
                                    >
                                        <Copy aria-hidden="true" />
                                        Copy the email address
                                    </Button>
                                )}
                                {order.buyer.address && (
                                    <Button
                                        type="button"
                                        size="lg"
                                        variant="outline"
                                        onClick={() =>
                                            copy(
                                                order.buyer.address
                                                    ?.text as string,
                                            )
                                        }
                                    >
                                        <Copy aria-hidden="true" />
                                        Copy the address for a label
                                    </Button>
                                )}
                            </div>
                            <p
                                role="status"
                                className="text-base text-muted-foreground"
                            >
                                {copied !== null &&
                                    (copied === order.buyer.email
                                        ? 'The email address is copied.'
                                        : 'The address is copied.')}
                            </p>
                        </>
                    )}
                    <p className="text-base text-muted-foreground">
                        The buyer has a page of their own for this order, which
                        shows them where it stands:{' '}
                        <a
                            href={order.buyer.page}
                            className={cn(linkClass, 'wrap-anywhere')}
                        >
                            open the buyer’s page
                        </a>
                        . Anyone with that address can see the order, so send it
                        only to the buyer.
                    </p>
                </Section>

                {paymentShown && (
                    <Section id="order-payment" title="The payment">
                        {order.can.check && (
                            <div className="grid gap-2">
                                <p className="text-base text-muted-foreground">
                                    The site asks the payment provider about
                                    every order by itself. If something here
                                    looks out of date, you can ask now.
                                </p>
                                <div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="lg"
                                        className="text-base"
                                        disabled={busy}
                                        onClick={() =>
                                            act(
                                                ['check'],
                                                'post',
                                                check.url(order.id),
                                            )
                                        }
                                    >
                                        <RefreshCw aria-hidden="true" />
                                        Check this payment again
                                    </Button>
                                </div>
                                {said('check')}
                            </div>
                        )}

                        {order.cannotCancel && (
                            <p
                                data-test="order-cannot-cancel"
                                className="text-base"
                            >
                                {order.cannotCancel}
                            </p>
                        )}

                        {order.can.cancel && (
                            <div className="grid gap-2">
                                <p className="text-base text-muted-foreground">
                                    This order has not been paid. Cancelling
                                    closes its payment page, so it cannot be
                                    paid any more, and lets what it holds be
                                    bought by someone else.
                                </p>
                                <div>
                                    <ConfirmDialog
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="lg"
                                                className="text-base"
                                            >
                                                Cancel this order…
                                            </Button>
                                        }
                                        title={`Cancel order ${order.number}?`}
                                        description="Its payment page is closed, so the buyer can no longer pay for it, and what it holds can be bought again. This cannot be undone; the buyer would have to order again."
                                        confirmLabel="Cancel the order"
                                        cancelLabel="Keep the order"
                                        tone="destructive"
                                        processing={busy}
                                        onConfirm={() =>
                                            act(
                                                ['cancel', 'payment'],
                                                'post',
                                                cancel.url(order.id),
                                            )
                                        }
                                    />
                                </div>
                                {said('cancel')}
                            </div>
                        )}

                        {order.can.end && (
                            <form
                                data-test="order-end"
                                className="grid gap-4 rounded-xl border border-border bg-card p-5 text-card-foreground"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    void act(
                                        ['end', 'payment'],
                                        'post',
                                        end.url(order.id),
                                        {
                                            reason,
                                            understood,
                                        },
                                    );
                                }}
                            >
                                <h3 className="text-lg font-semibold">
                                    End this order
                                </h3>
                                <p className="text-base">
                                    The site could not set up a payment page for
                                    this order, so its buyer was never asked to
                                    pay, and the time for it has run out. The
                                    site cannot be certain by itself that
                                    nothing was paid, so it keeps the order and
                                    what it holds until you end it. Ending it
                                    lets what it holds be bought again. If a
                                    payment turns up afterwards, the site will
                                    ask you to look at it.
                                </p>
                                <Field
                                    label="Why are you ending it?"
                                    hint="A few words, kept in the order’s history."
                                    error={errors.reason}
                                    required
                                >
                                    <Textarea
                                        name="reason"
                                        rows={2}
                                        value={reason}
                                        maxLength={limits.reason}
                                        onChange={(event) =>
                                            setReason(event.target.value)
                                        }
                                    />
                                </Field>
                                <div className="grid gap-1">
                                    {errors.understood && (
                                        <p
                                            role="alert"
                                            className="text-base font-medium text-destructive-foreground"
                                        >
                                            {errors.understood}
                                        </p>
                                    )}
                                    <Tick
                                        id="end-understood"
                                        checked={understood}
                                        onChange={setUnderstood}
                                    >
                                        I have read what ending this order does
                                    </Tick>
                                </div>
                                <div>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        size="lg"
                                        className="text-base"
                                        disabled={busy}
                                    >
                                        End this order
                                    </Button>
                                </div>
                                {said('end')}
                            </form>
                        )}
                        {said('payment')}
                    </Section>
                )}

                <Section id="order-note" title="Your own note">
                    <form
                        className="grid gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            void act(
                                ['note'],
                                'put',
                                saveNoteRoute.url(order.id),
                                {
                                    note,
                                    was: order.note,
                                },
                            );
                        }}
                    >
                        <Field
                            label="A note about this order"
                            optional
                            hint="Only people who can see orders in the studio see this. The buyer never does. It is saved when you press “Save the note”."
                            error={errors.note}
                        >
                            <Textarea
                                name="note"
                                rows={4}
                                value={note}
                                maxLength={limits.note}
                                onChange={(event) =>
                                    setNote(event.target.value)
                                }
                            />
                        </Field>
                        <div>
                            <Button
                                type="submit"
                                variant="outline"
                                size="lg"
                                className="text-base"
                                disabled={busy || note === order.note}
                            >
                                <Save aria-hidden="true" />
                                Save the note
                            </Button>
                        </div>
                    </form>
                    {said('note')}
                </Section>

                <Section id="order-history" title="What has happened">
                    <ol data-test="order-history" className="grid gap-3">
                        {order.history.map((entry, at) => (
                            <li
                                key={`${entry.at}-${at}`}
                                className="grid gap-x-6 text-base sm:grid-cols-[14rem_1fr]"
                            >
                                <time
                                    dateTime={entry.at}
                                    className="text-muted-foreground"
                                >
                                    {friendlyDate(entry.at)}
                                </time>
                                <span className="wrap-anywhere whitespace-pre-line">
                                    {entry.text}
                                </span>
                            </li>
                        ))}
                    </ol>
                </Section>

                {order.technical.length > 0 && (
                    <details
                        data-test="order-technical"
                        className="rounded-xl border border-border p-5"
                    >
                        <summary className="min-h-11 cursor-pointer rounded-sm text-base font-semibold outline-none focus-visible:ring-[3px] focus-visible:ring-ring">
                            Details for the person who looks after the site
                        </summary>
                        <p className="mt-3 text-base text-muted-foreground">
                            You do not need these to run the shop. They are what
                            the payment provider calls this order, for finding
                            it there.
                        </p>
                        <dl className="mt-3 grid gap-x-6 gap-y-2 text-base sm:grid-cols-[auto_1fr]">
                            {order.technical.map((row, at) => (
                                <div
                                    key={`${row.label}-${at}`}
                                    className="contents"
                                >
                                    <dt className="font-semibold">
                                        {row.label}
                                    </dt>
                                    <dd className="wrap-anywhere">
                                        {row.value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </details>
                )}
            </div>
        </>
    );
}
