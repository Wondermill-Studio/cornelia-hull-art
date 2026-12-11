import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Copy, Mail, Save, Send } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { ConfirmDialog, Field, PageHeader } from '@/components/studio';
import { RequestStatusLabel } from '@/components/studio/requests/request-status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { ANSWER_AT_TOP, useActionAnswer } from '@/hooks/use-action-answer';
import { useClipboard } from '@/hooks/use-clipboard';
import { friendlyDate, friendlyDateInSentence } from '@/lib/friendly-date';
import { cents, dollarsExact } from '@/lib/price';
import { submission } from '@/lib/submission';
import { cn } from '@/lib/utils';
import {
    close,
    decline,
    index,
    note as saveNoteRoute,
    reopen,
} from '@/routes/studio/requests';
import {
    discard,
    invite,
    save as saveQuote,
    send as sendQuote,
    withdraw,
} from '@/routes/studio/requests/quote';
import type { QuoteForm, RequestDetail } from '@/types';

type Props = {
    request: RequestDetail;
    limits: {
        note: number;
        decline: number;
        title: number;
        description: number;
        conditions: number;
        leadTime: number;
    };
};

type Errors = Record<string, string>;

const linkClass =
    'rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring';

const NOT_CONFIRMED =
    'The studio could not confirm that was done. Look at the request below, and try again if it has not changed.';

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

/**
 * One request, with everything that can be done to it: what was asked,
 * who asked, the quote (written, saved, then sent once and never
 * changed), declining or closing, the private note, and the request's
 * history in sentences. She writes to the requester from her own email;
 * nothing here takes money.
 *
 * The answer to an action is shown where its button is, not at the top of
 * a long page (useActionAnswer). The quote's total is shown while she
 * writes it and read back in the question before it is sent, worked out
 * from what she typed exactly as the server reads it (lib/price).
 */
export default function RequestShow({ request, limits }: Props) {
    const answer = usePage().flash?.requestAnswer;
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const [refusal, setRefusal] = useState<string | null>(null);
    const [copied, copy] = useClipboard();
    const [note, setNote] = useState(request.note ?? '');
    const [declineMessage, setDeclineMessage] = useState('');
    const [form, setForm] = useState<QuoteForm>(
        request.draft ?? request.suggested,
    );
    // The quote's form is shown at once for a new request and a saved
    // draft; after a quote was sent, only when she asks to write another.
    const [writing, setWriting] = useState(
        request.draft !== null || request.quote === null,
    );

    const set = (field: keyof QuoteForm, value: string) =>
        setForm((now) => ({ ...now, [field]: value }));

    const quote = request.quote;
    const formShown = request.can.writeQuote && writing;
    const endShown =
        request.can.decline ||
        request.can.close ||
        request.can.reopen ||
        Boolean(request.declineNote);
    // Where an answer can be shown on the page as it now stands.
    const places = new Set<string>([
        'quote',
        'note',
        ...(formShown ? ['quote-form'] : []),
        ...(quote ? ['sent-quote'] : []),
        ...(endShown ? ['end'] : []),
    ]);
    const answers = useActionAnswer((place) => places.has(place));

    // The amounts as the server will read them; null while one is not an
    // amount (the server then refuses it at its field).
    const priceCents = cents(form.price);
    const shippingCents = cents(form.shipping);
    const amounts =
        priceCents !== null && shippingCents !== null
            ? {
                  price: dollarsExact(priceCents),
                  shipping: dollarsExact(shippingCents),
                  total: dollarsExact(priceCents + shippingCents),
              }
            : null;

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
        done?: (now: RequestDetail) => void,
    ) => {
        const sent = submission();

        return new Promise<void>((finished) =>
            router.visit(url, {
                method,
                data: data as never,
                headers: sent.headers,
                preserveScroll: true,
                // What she typed and what was refused stay on the page.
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

                    const now = (page.props as unknown as Props).request;
                    setNote(now.note ?? '');
                    done?.(now);
                },
            }),
        );
    };

    /** After the quote's form was sent somewhere: show what the server now holds. */
    const afterQuote = (now: RequestDetail) => {
        setForm(now.draft ?? now.suggested);
        setWriting(now.draft !== null || now.quote === null);
    };

    const mailto = request.email
        ? `mailto:${encodeURIComponent(request.email)}?subject=${encodeURIComponent(request.mailSubject)}`
        : null;
    const storedNote = request.note ?? '';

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
                    <div
                        role="status"
                        data-test="request-answer"
                        data-type={answer.type}
                        className={cn(
                            'grid gap-3 rounded-xl border-2 bg-card p-4 text-lg text-card-foreground',
                            answer.type === 'warning'
                                ? 'border-foreground font-semibold'
                                : 'border-border',
                        )}
                    >
                        <p>{answer.message}</p>
                        {answer.copy && (
                            <div className="grid gap-3 font-normal">
                                <Field label="The buyer’s link to the quote">
                                    <Input
                                        readOnly
                                        data-test="quote-link"
                                        value={answer.copy}
                                        onFocus={(event) =>
                                            event.target.select()
                                        }
                                    />
                                </Field>
                                <div>
                                    <Button
                                        type="button"
                                        size="lg"
                                        variant="outline"
                                        className="text-base"
                                        onClick={() =>
                                            copy(answer.copy as string)
                                        }
                                    >
                                        <Copy aria-hidden="true" />
                                        Copy the link
                                    </Button>
                                </div>
                                {copied !== null && copied === answer.copy && (
                                    <p className="text-base text-muted-foreground">
                                        The link is copied.
                                    </p>
                                )}
                            </div>
                        )}
                    </div>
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

    return (
        <>
            <Head title={request.title} />

            <p className="mb-4">
                <Link href={index()} className={linkClass}>
                    <ArrowLeft
                        aria-hidden="true"
                        className="mr-1 inline size-4 align-[-0.125em]"
                    />
                    All requests
                </Link>
            </p>

            <PageHeader
                title={request.title}
                description={
                    <>
                        From {request.name}, sent{' '}
                        <time dateTime={request.at}>
                            {friendlyDateInSentence(request.at)}
                        </time>
                        .
                    </>
                }
                action={<RequestStatusLabel status={request.status} />}
            />

            <div ref={answers.root} className="grid max-w-3xl gap-10">
                <div className="grid gap-3">
                    <p
                        data-test="request-next"
                        className="text-lg font-semibold"
                    >
                        {request.status.next}
                    </p>

                    {said(ANSWER_AT_TOP)}
                </div>

                <Section id="request-asked" title="What they asked for">
                    <dl className="grid gap-x-6 gap-y-2 text-base sm:grid-cols-[auto_1fr]">
                        {request.asked.map((row) => (
                            <div key={row.label} className="contents">
                                <dt className="text-muted-foreground">
                                    {row.label}
                                </dt>
                                <dd className="wrap-anywhere">{row.value}</dd>
                            </div>
                        ))}
                    </dl>
                    {request.series &&
                        (request.series.url ? (
                            <p className="text-base">
                                <Link
                                    href={request.series.url}
                                    className={linkClass}
                                >
                                    Open the series “{request.series.title}”
                                </Link>
                            </p>
                        ) : (
                            request.series.trashed && (
                                <p className="text-base text-muted-foreground">
                                    The series is in the trash now.
                                </p>
                            )
                        ))}
                    {request.message ? (
                        <div className="grid gap-1">
                            <h3 className="text-lg font-semibold">
                                In their words
                            </h3>
                            <p
                                data-test="request-message"
                                className="rounded-xl border border-border bg-card p-5 text-lg wrap-anywhere whitespace-pre-line text-card-foreground"
                            >
                                {request.message}
                            </p>
                        </div>
                    ) : (
                        <p className="text-base text-muted-foreground">
                            They wrote nothing more.
                        </p>
                    )}
                </Section>

                <Section id="request-who" title="Who asked">
                    {request.detailsRemoved ? (
                        <p className="text-base text-muted-foreground">
                            The requester’s name and email address have been
                            removed from this request.
                        </p>
                    ) : (
                        <>
                            <p className="text-lg wrap-anywhere">
                                {request.name}
                                {request.email && (
                                    <>
                                        <br />
                                        {request.email}
                                    </>
                                )}
                            </p>
                            {mailto && (
                                <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                                    <Button asChild size="lg">
                                        <a href={mailto}>
                                            <Mail aria-hidden="true" />
                                            Reply by email
                                        </a>
                                    </Button>
                                    <Button
                                        type="button"
                                        size="lg"
                                        variant="outline"
                                        onClick={() =>
                                            copy(request.email as string)
                                        }
                                    >
                                        <Copy aria-hidden="true" />
                                        Copy the email address
                                    </Button>
                                </div>
                            )}
                            <p
                                role="status"
                                className="text-base text-muted-foreground"
                            >
                                {copied !== null &&
                                    copied === request.email &&
                                    'The email address is copied.'}
                            </p>
                            <p className="text-base text-muted-foreground">
                                “Reply by email” opens your own email program.
                                Talk the piece over there, and ask for
                                photographs there if you need them. The website
                                keeps no copy of what you write to each other.
                            </p>
                        </>
                    )}
                </Section>

                <Section id="request-quote" title="The quote">
                    {quote === null && !request.can.writeQuote && (
                        <p className="text-base text-muted-foreground">
                            No quote was sent for this request.
                        </p>
                    )}

                    {quote && (
                        <div
                            data-test="sent-quote"
                            data-state={quote.state}
                            className="grid gap-3 rounded-xl border border-border bg-card p-5 text-card-foreground"
                        >
                            <p className="text-lg font-semibold">
                                {quote.stateLabel}
                            </p>
                            <p className="text-base text-muted-foreground">
                                Sent{' '}
                                <time dateTime={quote.sent}>
                                    {friendlyDateInSentence(quote.sent)}
                                </time>
                                .{' '}
                                {quote.state === 'sent' &&
                                    (quote.opened
                                        ? `The buyer first opened it ${friendlyDateInSentence(quote.opened)}. `
                                        : 'The buyer has not opened it yet. ')}
                                {quote.state === 'sent' &&
                                    `It can be paid until the end of ${quote.payUntil}.`}
                                {quote.state === 'sent' &&
                                    quote.paying &&
                                    ' The buyer has started paying and has not finished.'}
                            </p>
                            <div className="grid gap-1">
                                <p className="text-lg font-semibold wrap-anywhere">
                                    {quote.title}
                                </p>
                                <p className="text-base text-muted-foreground">
                                    {quote.kind}
                                </p>
                            </div>
                            <p className="text-base wrap-anywhere whitespace-pre-line">
                                {quote.description}
                            </p>
                            {quote.leadTime && (
                                <p className="text-base wrap-anywhere">
                                    How long it takes: {quote.leadTime}
                                </p>
                            )}
                            {quote.conditions && (
                                <p className="text-base wrap-anywhere whitespace-pre-line">
                                    Your notes to the buyer: {quote.conditions}
                                </p>
                            )}
                            <p
                                data-test="sent-quote-total"
                                className="text-base"
                            >
                                {quote.price} + {quote.shipping} shipping ={' '}
                                <span className="font-semibold">
                                    {quote.total}
                                </span>
                                , before any tax the payment page adds.
                            </p>
                            {quote.order && (
                                <p className="text-base">
                                    <Link
                                        href={quote.order.url}
                                        data-test="quote-order"
                                        className={linkClass}
                                    >
                                        Open order {quote.order.number}
                                    </Link>
                                </p>
                            )}
                            {quote.invitation && (
                                <div
                                    role="status"
                                    data-test="quote-invitation"
                                    data-state={quote.invitation}
                                    className="grid justify-items-start gap-3 rounded-xl border-2 border-foreground bg-card p-4 text-base font-semibold text-card-foreground"
                                >
                                    <p>
                                        {quote.invitation === 'failed'
                                            ? 'The email with this quote’s link could not be sent, so the buyer does not have it.'
                                            : 'The email with this quote’s link has not gone out, so the buyer does not have it yet.'}{' '}
                                        You can send it now. The buyer gets a
                                        new link.
                                    </p>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="lg"
                                        className="text-base"
                                        disabled={busy || !request.canBePaid}
                                        onClick={() =>
                                            act(
                                                ['sent-quote'],
                                                'post',
                                                invite.url(request.id),
                                                {},
                                                afterQuote,
                                            )
                                        }
                                    >
                                        Send the quote’s email again
                                    </Button>
                                </div>
                            )}
                            <p className="text-base text-muted-foreground">
                                A quote that was sent is never changed. To offer
                                something different, write a new quote: it
                                replaces this one.
                            </p>
                            {request.can.withdraw && (
                                <div>
                                    <ConfirmDialog
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="lg"
                                                className="text-base"
                                            >
                                                {quote.state ===
                                                'being_withdrawn'
                                                    ? 'Try again to withdraw it…'
                                                    : 'Withdraw this quote…'}
                                            </Button>
                                        }
                                        title="Withdraw this quote?"
                                        description="The buyer will no longer be able to pay it, and is emailed a short note saying that it was withdrawn. If they have a payment page open, the site closes it first. If they pay at that very moment, the payment stands and you are told."
                                        confirmLabel="Withdraw the quote"
                                        processing={busy}
                                        onConfirm={() =>
                                            act(
                                                ['sent-quote', 'quote'],
                                                'post',
                                                withdraw.url(request.id),
                                                {},
                                                afterQuote,
                                            )
                                        }
                                    />
                                </div>
                            )}
                        </div>
                    )}
                    {said('sent-quote')}

                    {request.earlier.length > 0 && (
                        <div className="grid gap-1">
                            <h3 className="text-lg font-semibold">
                                Earlier quotes
                            </h3>
                            <ul className="grid gap-1 text-base text-muted-foreground">
                                {request.earlier.map((earlier) => (
                                    <li key={earlier.sent}>
                                        <time dateTime={earlier.sent}>
                                            {friendlyDate(earlier.sent)}
                                        </time>
                                        {' · '}
                                        {earlier.total}
                                        {' · '}
                                        {earlier.state}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {request.can.writeQuote && !writing && (
                        <div>
                            <Button
                                type="button"
                                size="lg"
                                variant="outline"
                                className="text-base"
                                onClick={() => setWriting(true)}
                            >
                                {request.can.replaces
                                    ? 'Write a new quote to replace it'
                                    : 'Write a new quote'}
                            </Button>
                        </div>
                    )}

                    {formShown && (
                        <form
                            data-test="quote-form"
                            className="grid gap-5"
                            onSubmit={(event) => {
                                event.preventDefault();
                                void act(
                                    ['quote-form', 'sent-quote', 'quote'],
                                    'put',
                                    saveQuote.url(request.id),
                                    form,
                                    afterQuote,
                                );
                            }}
                        >
                            <p className="text-base text-muted-foreground">
                                {request.can.replaces
                                    ? 'This new quote replaces the one above. When you send it, the earlier quote can no longer be paid, and the buyer’s email says so.'
                                    : 'Write what you will make and what it costs, as you agreed it with the buyer. You can save it and come back; the buyer sees nothing until you send it.'}
                            </p>
                            <Field
                                label="Title"
                                hint="What the piece is called on the quote and on the buyer’s order."
                                error={errors.title}
                                required
                            >
                                <Input
                                    name="title"
                                    value={form.title}
                                    maxLength={limits.title}
                                    onChange={(event) =>
                                        set('title', event.target.value)
                                    }
                                />
                            </Field>
                            <Field
                                label="What you will make"
                                hint="In your words: the piece, its size, colours, anything you agreed. The buyer reads this before paying, and it is kept with the order."
                                error={errors.description}
                                required
                            >
                                <Textarea
                                    name="description"
                                    rows={6}
                                    value={form.description}
                                    maxLength={limits.description}
                                    onChange={(event) =>
                                        set('description', event.target.value)
                                    }
                                />
                            </Field>
                            <div className="grid gap-5 sm:grid-cols-2">
                                <Field
                                    label="Price, in dollars"
                                    hint="For everything in this quote together."
                                    error={errors.price}
                                    required
                                >
                                    <Input
                                        name="price"
                                        inputMode="decimal"
                                        value={form.price}
                                        onChange={(event) =>
                                            set('price', event.target.value)
                                        }
                                    />
                                </Field>
                                <Field
                                    label="Shipping, in dollars"
                                    hint="Within the United States. Use 0 for none."
                                    error={errors.shipping}
                                    required
                                >
                                    <Input
                                        name="shipping"
                                        inputMode="decimal"
                                        value={form.shipping}
                                        onChange={(event) =>
                                            set('shipping', event.target.value)
                                        }
                                    />
                                </Field>
                                <p
                                    data-test="quote-total"
                                    className="text-base text-muted-foreground sm:col-span-2"
                                >
                                    {amounts ? (
                                        <>
                                            Total the buyer pays:{' '}
                                            <span className="font-semibold text-foreground tabular-nums">
                                                {amounts.total}
                                            </span>
                                            , before any tax the payment page
                                            adds.
                                        </>
                                    ) : (
                                        'The total the buyer pays shows here once the price and the shipping are both amounts.'
                                    )}
                                </p>
                            </div>
                            <Field
                                label="How long it takes"
                                optional
                                hint="For example “Ready to send in about four weeks”."
                                error={errors.lead_time}
                            >
                                <Input
                                    name="lead_time"
                                    value={form.lead_time}
                                    maxLength={limits.leadTime}
                                    onChange={(event) =>
                                        set('lead_time', event.target.value)
                                    }
                                />
                            </Field>
                            <Field
                                label="Anything else the buyer should know"
                                optional
                                hint="For example that a made-to-order piece cannot be returned, or what you need from them first."
                                error={errors.conditions}
                            >
                                <Textarea
                                    name="conditions"
                                    rows={3}
                                    value={form.conditions}
                                    maxLength={limits.conditions}
                                    onChange={(event) =>
                                        set('conditions', event.target.value)
                                    }
                                />
                            </Field>
                            <Field
                                label="Last day the quote can be paid"
                                hint="After this day the buyer can no longer pay it, and you can write a new one."
                                error={errors.valid_until}
                                required
                                className="max-w-xs"
                            >
                                <Input
                                    name="valid_until"
                                    type="date"
                                    value={form.valid_until}
                                    onChange={(event) =>
                                        set('valid_until', event.target.value)
                                    }
                                />
                            </Field>

                            {!request.canBePaid && (
                                <p
                                    data-test="quote-shop-off"
                                    className="rounded-xl border-2 border-foreground bg-card p-4 text-base font-semibold text-card-foreground"
                                >
                                    The shop is off, so a quote cannot be sent
                                    yet: the buyer could not pay it. You can
                                    save it. Turn the shop on in Site settings
                                    to send it.
                                </p>
                            )}

                            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                                <ConfirmDialog
                                    trigger={
                                        <Button
                                            type="button"
                                            size="lg"
                                            disabled={
                                                busy || !request.canBePaid
                                            }
                                        >
                                            <Send aria-hidden="true" />
                                            Send to the buyer…
                                        </Button>
                                    }
                                    title={
                                        request.can.replaces
                                            ? 'Send this quote, replacing the earlier one?'
                                            : 'Send this quote to the buyer?'
                                    }
                                    description={
                                        <>
                                            <span
                                                data-test="quote-read-back"
                                                className="mb-3 block text-foreground"
                                            >
                                                <span className="block font-semibold wrap-anywhere">
                                                    {form.title.trim()
                                                        ? `“${form.title.trim()}”`
                                                        : 'No title yet'}
                                                </span>
                                                {amounts ? (
                                                    <span className="block tabular-nums">
                                                        {amounts.price} +{' '}
                                                        {amounts.shipping}{' '}
                                                        shipping ={' '}
                                                        <span className="font-semibold">
                                                            {amounts.total}
                                                        </span>
                                                        , before any tax the
                                                        payment page adds.
                                                    </span>
                                                ) : (
                                                    <span className="block">
                                                        The price or the
                                                        shipping is not an
                                                        amount yet, so there is
                                                        no total to read back.
                                                        The quote is not sent
                                                        until both are right.
                                                    </span>
                                                )}
                                            </span>
                                            {request.email
                                                ? `It is emailed to ${request.email} with a link to pay. Once sent it cannot be changed, only replaced or withdrawn.`
                                                : 'This request has no email address any more, so nobody is emailed: you are shown the link to send yourself. Once written it cannot be changed, only replaced or withdrawn.'}
                                        </>
                                    }
                                    confirmLabel="Send the quote"
                                    processing={busy}
                                    onConfirm={() =>
                                        act(
                                            [
                                                'quote-form',
                                                'sent-quote',
                                                'quote',
                                            ],
                                            'post',
                                            sendQuote.url(request.id),
                                            form,
                                            afterQuote,
                                        )
                                    }
                                />
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="lg"
                                    disabled={busy}
                                >
                                    <Save aria-hidden="true" />
                                    Save without sending
                                </Button>
                                {request.draft !== null && (
                                    <ConfirmDialog
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="lg"
                                                disabled={busy}
                                            >
                                                Discard this draft…
                                            </Button>
                                        }
                                        title="Discard this unsent quote?"
                                        description={
                                            <>
                                                <span
                                                    data-test="quote-to-discard"
                                                    className="mb-3 block text-foreground"
                                                >
                                                    <span className="block font-semibold wrap-anywhere">
                                                        {form.title.trim()
                                                            ? `“${form.title.trim()}”`
                                                            : 'No title yet'}
                                                    </span>
                                                    {amounts && (
                                                        <span className="block tabular-nums">
                                                            {amounts.price} +{' '}
                                                            {amounts.shipping}{' '}
                                                            shipping ={' '}
                                                            {amounts.total}
                                                        </span>
                                                    )}
                                                </span>
                                                The saved draft is thrown away:
                                                its price, its shipping and
                                                everything you wrote for it,
                                                with anything typed here since
                                                you saved. Nothing was sent to
                                                the buyer, and nothing is sent
                                                now. This cannot be undone; you
                                                would write the quote again.
                                            </>
                                        }
                                        confirmLabel="Discard the draft"
                                        cancelLabel="Keep the draft"
                                        tone="destructive"
                                        processing={busy}
                                        onConfirm={() =>
                                            act(
                                                [
                                                    'quote-form',
                                                    'sent-quote',
                                                    'quote',
                                                ],
                                                'delete',
                                                discard.url(request.id),
                                                {},
                                                afterQuote,
                                            )
                                        }
                                    />
                                )}
                            </div>
                            {said('quote-form')}
                        </form>
                    )}
                    {said('quote')}
                </Section>

                {endShown && (
                    <Section id="request-end" title="Decline or close">
                        {request.declineNote && (
                            <div className="grid gap-1">
                                <h3 className="text-lg font-semibold">
                                    What you wrote when declining
                                </h3>
                                <p className="text-base wrap-anywhere whitespace-pre-line">
                                    {request.declineNote}
                                </p>
                            </div>
                        )}

                        {request.can.decline && (
                            <form
                                className="grid gap-4"
                                onSubmit={(event) => event.preventDefault()}
                            >
                                <Field
                                    label="A message to the requester"
                                    optional
                                    hint="If you decline, they are emailed that you cannot take the request, with these words if you write any."
                                    error={errors.message}
                                >
                                    <Textarea
                                        name="message"
                                        rows={3}
                                        value={declineMessage}
                                        maxLength={limits.decline}
                                        onChange={(event) =>
                                            setDeclineMessage(
                                                event.target.value,
                                            )
                                        }
                                    />
                                </Field>
                                <div>
                                    <ConfirmDialog
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="lg"
                                                className="text-base"
                                            >
                                                Decline this request…
                                            </Button>
                                        }
                                        title="Decline this request?"
                                        description="The requester is emailed that you cannot take it. This cannot be undone: if you change your mind, they would have to ask again."
                                        confirmLabel="Decline and email them"
                                        processing={busy}
                                        onConfirm={() =>
                                            act(
                                                ['end', 'quote'],
                                                'post',
                                                decline.url(request.id),
                                                { message: declineMessage },
                                                (now) => {
                                                    setDeclineMessage('');
                                                    afterQuote(now);
                                                },
                                            )
                                        }
                                    />
                                </div>
                            </form>
                        )}

                        {request.can.close && (
                            <div className="grid gap-2 border-t border-border pt-4">
                                <p className="text-base text-muted-foreground">
                                    Closing puts the request away without
                                    telling the requester anything: for one that
                                    came to nothing, or that you settled by
                                    email. You can open it again.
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
                                                ['end', 'quote'],
                                                'post',
                                                close.url(request.id),
                                                {},
                                                afterQuote,
                                            )
                                        }
                                    >
                                        Close without telling them
                                    </Button>
                                </div>
                            </div>
                        )}

                        {request.can.reopen && (
                            <div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="lg"
                                    className="text-base"
                                    disabled={busy}
                                    onClick={() =>
                                        act(
                                            ['end', 'quote'],
                                            'post',
                                            reopen.url(request.id),
                                            {},
                                            afterQuote,
                                        )
                                    }
                                >
                                    Open this request again
                                </Button>
                            </div>
                        )}
                        {said('end')}
                    </Section>
                )}

                <Section id="request-note" title="Your own note">
                    <form
                        className="grid gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            void act(
                                ['note'],
                                'put',
                                saveNoteRoute.url(request.id),
                                {
                                    note,
                                    was: storedNote,
                                },
                            );
                        }}
                    >
                        <Field
                            label="A note about this request"
                            optional
                            hint="Only people who can see requests in the studio see this. The requester never does. It is saved when you press “Save the note”."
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
                                disabled={busy || note === storedNote}
                            >
                                <Save aria-hidden="true" />
                                Save the note
                            </Button>
                        </div>
                    </form>
                    {said('note')}
                </Section>

                <Section id="request-history" title="What has happened">
                    <ol data-test="request-history" className="grid gap-3">
                        {request.history.map((entry, at) => (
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
            </div>
        </>
    );
}
