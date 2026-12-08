import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Panel } from '@/components/site/panel';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { useIsLeavingPage } from '@/motion';
import type { PublicLink, PublicPageProps } from '@/types';

type QuoteState = 'open' | 'paying' | 'paid' | 'ran-out' | 'closed';

type QuoteProps = PublicPageProps & {
    state: QuoteState;
    /** The quote as it was sent; only while it can be paid, is being paid or was paid. */
    quote: {
        title: string;
        /** "Commission", or "Made to order, Sheep". */
        kind: string;
        description: string;
        leadTime?: string;
        conditions?: string;
        price: string;
        shipping: string;
        /** What was charged, once paid. */
        tax?: string;
        /** Not paid yet, and the payment page works the tax out. */
        taxAtPayment?: boolean;
        total: string;
        payUntil: string;
    } | null;
    ranOutOn: string | null;
    payHref: string | null;
    cancelHref: string | null;
    /** Whether the site can take a payment now. */
    canPay: boolean;
    orderHref: string | null;
    /** Said once, after a press that could not go on. */
    notice: string | null;
    contactHref: string | null;
    galleryHref: string;
    policies: PublicLink[];
};

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

const words: Record<QuoteState, { title: string; text: string }> = {
    open: {
        title: 'Your quote from Cornelia',
        text: 'This is what Cornelia will make for you, and what it costs. If you are happy with it, you can pay here. Your piece is made once you have paid, then sent to you.',
    },
    paying: {
        title: 'You started paying for this quote',
        text: 'The payment was not finished. You can go on to the payment page, or cancel it. Nothing has been charged unless you completed the payment page.',
    },
    paid: {
        title: 'This quote has been paid',
        text: 'Thank you. Your order’s own page shows how it is getting on.',
    },
    'ran-out': {
        title: 'This quote has run out',
        text: 'It was not paid by its last day, so it can no longer be paid here. If you would still like the piece, reply to Cornelia’s email and ask her for a new quote.',
    },
    closed: {
        title: 'This quote is no longer open',
        text: 'It cannot be paid. If you have a question, reply to Cornelia’s email.',
    },
};

/**
 * A quote's invitation to pay
 * (App\Http\Controllers\Shop\QuoteController): the quote exactly as it
 * was sent, and one button. A quote that was withdrawn or replaced says
 * only that it is no longer open.
 */
export default function Quote({
    state,
    quote,
    ranOutOn,
    payHref,
    cancelHref,
    canPay,
    orderHref,
    notice,
    contactHref,
    galleryHref,
    policies,
}: QuoteProps) {
    const leaving = useIsLeavingPage();
    const [busy, setBusy] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const say = words[state];

    const press = (href: string | null, after?: () => void) => {
        if (!href || busy || leaving) {
            return;
        }

        router.post(
            href,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => {
                    setBusy(false);
                    after?.();
                },
            },
        );
    };

    return (
        <article
            aria-labelledby="page-title"
            data-state={state}
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
        >
            <div className="flex flex-col gap-3">
                <h1 id="page-title" className="text-h1 text-balance">
                    {say.title}
                </h1>
                <p role="status" className="text-lead text-muted-foreground">
                    {say.text}
                    {state === 'ran-out' && ranOutOn
                        ? ` Its last day was ${ranOutOn}.`
                        : ''}
                </p>
            </div>

            {notice && (
                <p
                    role="alert"
                    data-test="quote-notice"
                    className="rounded-tile border border-destructive p-4 text-body font-semibold text-destructive-foreground"
                >
                    {notice}
                </p>
            )}

            {quote && (
                <Panel asChild variant="solid" className="p-6 sm:p-8 lg:p-8">
                    <section
                        aria-labelledby="quote-what"
                        data-test="quote-terms"
                        className="flex flex-col gap-4 text-body"
                    >
                        <div className="flex flex-col gap-1">
                            <h2
                                id="quote-what"
                                className="text-h3 wrap-anywhere"
                            >
                                {quote.title}
                            </h2>
                            <p className="text-small text-muted-foreground">
                                {quote.kind}
                            </p>
                        </div>
                        <p
                            data-test="quote-description"
                            className="wrap-anywhere whitespace-pre-line"
                        >
                            {quote.description}
                        </p>
                        {quote.leadTime && (
                            <p className="wrap-anywhere">
                                <span className="font-semibold">
                                    How long it takes:
                                </span>{' '}
                                {quote.leadTime}
                            </p>
                        )}
                        {quote.conditions && (
                            <div className="flex flex-col gap-1">
                                <h3 className="font-semibold">
                                    Cornelia’s notes
                                </h3>
                                <p
                                    data-test="quote-conditions"
                                    className="wrap-anywhere whitespace-pre-line"
                                >
                                    {quote.conditions}
                                </p>
                            </div>
                        )}
                        <dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-2 border-t border-border pt-4">
                            <dt className="text-muted-foreground">Price</dt>
                            <dd className="text-right">{quote.price}</dd>
                            <dt className="text-muted-foreground">
                                Shipping within the United States
                            </dt>
                            <dd className="text-right">{quote.shipping}</dd>
                            {quote.tax && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Tax
                                    </dt>
                                    <dd className="text-right">{quote.tax}</dd>
                                </>
                            )}
                            <dt className="border-t border-border pt-2 font-semibold">
                                Total
                            </dt>
                            <dd
                                data-test="quote-total"
                                className="border-t border-border pt-2 text-right font-semibold"
                            >
                                {quote.total}
                            </dd>
                        </dl>
                        {quote.taxAtPayment && (
                            <p className="text-small text-muted-foreground">
                                Any tax that applies is added and shown on the
                                payment page, before you pay.
                            </p>
                        )}
                        {state !== 'paid' && (
                            <p className="text-small text-muted-foreground">
                                This quote can be paid until {quote.payUntil}.
                            </p>
                        )}
                    </section>
                </Panel>
            )}

            {state === 'open' && (
                <div className="flex flex-col gap-3">
                    {canPay ? (
                        <>
                            <div>
                                <Button
                                    type="button"
                                    size="lg"
                                    disabled={busy}
                                    onClick={() => press(payHref)}
                                    className="text-small tracking-caps uppercase"
                                >
                                    Pay for this
                                </Button>
                            </div>
                            <p className="text-small text-muted-foreground">
                                You pay on the payment provider’s page, and give
                                the address it is sent to there. If you would
                                like something changed, do not pay: reply to
                                Cornelia’s email instead.
                            </p>
                        </>
                    ) : (
                        <p role="alert" className="text-body font-semibold">
                            Paying on the website is not possible at the moment.
                            Please reply to Cornelia’s email and she will help.
                        </p>
                    )}
                    <p className="text-small text-muted-foreground">
                        Anyone who has the address of this page can see this
                        quote and pay for it. Keep it to yourself.
                    </p>
                </div>
            )}

            {state === 'paying' && (
                <div className="flex flex-col gap-4">
                    <div>
                        <Button
                            type="button"
                            size="lg"
                            disabled={busy}
                            onClick={() => press(payHref)}
                            className="text-small tracking-caps uppercase"
                        >
                            Go on to payment
                        </Button>
                    </div>
                    {cancelHref && (
                        <div
                            data-test="quote-cancel"
                            className="flex flex-col gap-3 border-t border-border pt-4"
                        >
                            {cancelling ? (
                                <>
                                    <p className="text-body">
                                        Cancel this payment? If you have not
                                        paid, nothing is charged. The quote
                                        stays open until its last day.
                                    </p>
                                    <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                                        <Button
                                            type="button"
                                            size="lg"
                                            disabled={busy}
                                            onClick={() =>
                                                press(cancelHref, () =>
                                                    setCancelling(false),
                                                )
                                            }
                                            className="text-small tracking-caps uppercase"
                                        >
                                            Yes, cancel it
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="lg"
                                            disabled={busy}
                                            onClick={() => setCancelling(false)}
                                            className="text-small tracking-caps uppercase"
                                        >
                                            Keep it
                                        </Button>
                                    </div>
                                </>
                            ) : (
                                <p className="text-small text-muted-foreground">
                                    Changed your mind?{' '}
                                    <button
                                        type="button"
                                        onClick={() => setCancelling(true)}
                                        className={cn(
                                            linkStyle,
                                            'cursor-pointer underline',
                                        )}
                                    >
                                        Cancel this payment
                                    </button>
                                </p>
                            )}
                        </div>
                    )}
                </div>
            )}

            {orderHref && <MoreLink href={orderHref}>See your order</MoreLink>}

            {policies.length > 0 && (
                <ul
                    aria-label="Shop policies"
                    className="flex flex-wrap gap-x-6 gap-y-1 text-small"
                >
                    {policies.map((policy) => (
                        <li key={policy.href}>
                            <SiteLink href={policy.href} className={linkStyle}>
                                {policy.label}
                            </SiteLink>
                        </li>
                    ))}
                </ul>
            )}

            <div className="flex flex-wrap gap-x-7 gap-y-2">
                {contactHref && state !== 'open' && state !== 'paid' && (
                    <MoreLink href={contactHref}>Write to Cornelia</MoreLink>
                )}
                <MoreLink href={galleryHref} plain>
                    Go to the gallery
                </MoreLink>
            </div>
        </article>
    );
}

Quote.layout = publicPage();
