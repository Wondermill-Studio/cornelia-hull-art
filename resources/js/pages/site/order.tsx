import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { ArtworkImage } from '@/components/site/artwork-image';
import { BusyLabel } from '@/components/site/busy-label';
import { PageFrame, PageTitle } from '@/components/site/page-frame';
import { Panel } from '@/components/site/panel';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { InlineConfirm } from '@/components/site/inline-confirm';
import { Button } from '@/components/ui/button';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { useIsLeavingPage } from '@/motion';
import type { PublicImage, PublicLink, PublicPageProps } from '@/types';

type OrderState =
    | 'confirming'
    | 'paid'
    | 'sent'
    | 'not-completed'
    | 'cancelled'
    | 'refunded'
    | 'attention';

type OrderLine = {
    title: string;
    detail?: string;
    quantity: number;
    unitPrice: string;
    total: string;
    note?: string;
    /** Made for her first, then sent. */
    toMake?: boolean;
    /** How long making it takes, in Cornelia's words when it was ordered. */
    leadTime?: string;
    /** Paid from a quote: what Cornelia agreed to make, as the quote said it. */
    agreed?: { description: string; conditions: string | null };
    /** The studio could not make or send this one. */
    declined?: boolean;
    href?: string;
    image?: PublicImage;
};

type OrderProps = PublicPageProps & {
    order: {
        number: string;
        state: OrderState;
        placed?: string;
        lines: OrderLine[];
        totals: {
            subtotal: string;
            shipping: string;
            tax?: string;
            total: string;
            refunded?: string;
        };
        /** As the buyer typed it at the payment page; only once paid. */
        sendTo?: { name: string | null; lines: string[] };
        email?: string;
        /** The site recorded sending her confirmation to that address. */
        confirmationSent?: boolean;
        shipments?: { carrier?: string; tracking?: string; sent?: string }[];
    };
    /** While payment is being confirmed: where to ask the shop to look again. */
    checkHref: string | null;
    /** While the payment page is still open: the way back to it. */
    payHref: string | null;
    /** While the order is not paid: where "Cancel this order" posts. */
    cancelHref: string | null;
    /** Said once, when "Cancel this order" could not do it. */
    notice: string | null;
    /** The cart she ordered from, while the shop is on. Never for a quote's order. */
    cartHref: string | null;
    /** Only for an order begun from a quote: its last day, while it can still be paid. */
    quote: { openUntil: string | null } | null;
    galleryHref: string;
    contactHref: string | null;
    policies: PublicLink[];
};

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

/*
 * How long to wait before each look, in seconds: quickly at first, when
 * the gateway's word is most likely a moment away, then slowly. After the
 * last one the page stops asking by itself and offers a button.
 */
const waits = [2, 3, 4, 6, 8, 10, 15, 20, 30, 30, 60, 60];

/** Paid, with something in it that Cornelia makes first. */
const TO_MAKE =
    'What is made to order will be made for you first. Then your order is packed and sent to the address below. This page will show when it has been sent.';

const words: Record<OrderState, { title: string; text: string }> = {
    confirming: {
        title: 'Waiting for your payment to be confirmed',
        text: 'This order is not marked as paid yet. If you have just paid, the payment provider’s confirmation is on its way: this page checks by itself and will change when it arrives. That usually takes a few seconds.',
    },
    paid: {
        title: 'Thank you. Your order is paid.',
        text: 'Your order will be packed and sent to the address below. This page will show when it has been sent.',
    },
    sent: {
        title: 'Your order has been sent',
        text: 'It is on its way to the address below.',
    },
    'not-completed': {
        title: 'This order was not paid',
        text: 'The payment was not completed, so nothing was charged and nothing is being kept for you.',
    },
    cancelled: {
        title: 'This order was cancelled',
        text: 'Nothing more will happen with it.',
    },
    refunded: {
        title: 'This order was refunded',
        text: 'Your payment has been returned in full.',
    },
    attention: {
        title: 'We are looking into this order',
        text: 'Something about this order needs a person to look at it. You do not need to do anything: we will be in touch.',
    },
};

/**
 * The buyer's own page for her order
 * (App\Http\Controllers\Shop\OrderController). It shows what the shop has
 * recorded and never decides anything itself: while the order waits for
 * its payment it asks the shop to look again, gently, and stops when the
 * order is settled, when the visitor leaves, or after a few minutes.
 */
export default function Order({
    order,
    checkHref,
    payHref,
    cancelHref,
    notice,
    cartHref,
    quote,
    galleryHref,
    contactHref,
    policies,
}: OrderProps) {
    const leaving = useIsLeavingPage();
    const [looks, setLooks] = useState(0);
    // Which press is on its way; its button says so.
    const [pending, setPending] = useState<'pay' | 'cancel' | null>(null);
    const busy = pending !== null;
    const inFlight = useRef(false);
    const state = words[order.state];
    const settled = checkHref === null;
    const asking = !settled && looks < waits.length;

    const look = useEffectEvent(() => {
        if (!checkHref || leaving || inFlight.current) {
            return;
        }

        inFlight.current = true;
        router.post(
            checkHref,
            {},
            {
                // In the background: it neither holds up a page she
                // chooses meanwhile nor is applied once she has left.
                async: true,
                preserveScroll: true,
                preserveState: true,
                // A look that fails is not hers to hear about: the next
                // look, or the page's own words, say where the order is.
                // Left to the site's notice, it would be told as the
                // failure of whatever she pressed meanwhile.
                onHttpException: () => false,
                onNetworkError: () => false,
                onFinish: () => {
                    inFlight.current = false;
                    setLooks((count) => count + 1);
                },
            },
        );
    });

    useEffect(() => {
        if (!asking || leaving) {
            return;
        }

        const timer = window.setTimeout(look, waits[looks] * 1000);

        return () => window.clearTimeout(timer);
    }, [asking, leaving, looks]);

    const [cancelling, setCancelling] = useState(false);

    const cancelOrder = () => {
        if (!cancelHref || busy || leaving) {
            return;
        }

        router.post(
            cancelHref,
            {},
            {
                preserveScroll: true,
                onStart: () => setPending('cancel'),
                onFinish: () => {
                    setPending(null);
                    setCancelling(false);
                },
            },
        );
    };

    const goToPayment = () => {
        if (!payHref || busy || leaving) {
            return;
        }

        router.post(
            payHref,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setPending('pay'),
                onFinish: () => setPending(null),
            },
        );
    };

    // No line has a picture (made to order, a quote, pieces no longer on
    // the site): the words start at the left edge, with no empty box
    // beside them. With some pictured, every line keeps the box, so the
    // titles stay in one column.
    const pictured = order.lines.some((line) => line.image);
    const made = order.state === 'sent';

    return (
        <PageFrame data-state={order.state}>
            <div className="flex flex-col gap-3">
                <p className="text-small text-muted-foreground">
                    Order {order.number}
                    {order.placed ? ` · ${order.placed}` : ''}
                </p>
                <PageTitle>{state.title}</PageTitle>
                <p role="status" className="text-lead text-muted-foreground">
                    {order.state === 'paid' &&
                    order.lines.some((line) => line.toMake && !line.declined)
                        ? TO_MAKE
                        : state.text}
                </p>
            </div>

            {notice && (
                <p
                    role="alert"
                    data-test="order-notice"
                    className="rounded-tile border border-destructive p-4 text-body font-semibold text-destructive-foreground"
                >
                    {notice}
                </p>
            )}

            {order.state === 'confirming' && (
                <div className="flex flex-col gap-4">
                    {!asking && (
                        <p className="text-body">
                            This page has stopped checking by itself.
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                        {payHref && (
                            <Button
                                type="button"
                                size="lg"
                                disabled={busy}
                                onClick={goToPayment}
                                className="text-small tracking-caps uppercase"
                            >
                                <BusyLabel
                                    busy={pending === 'pay'}
                                    working="Opening…"
                                >
                                    Go to the payment page
                                </BusyLabel>
                            </Button>
                        )}
                        {!asking && (
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                onClick={() => setLooks(0)}
                                className="text-small tracking-caps uppercase"
                            >
                                Check again
                            </Button>
                        )}
                        {cartHref && (
                            <MoreLink href={cartHref} plain>
                                Back to your cart
                            </MoreLink>
                        )}
                    </div>
                    {payHref && (
                        <p className="text-small text-muted-foreground">
                            {quote
                                ? 'If you have not paid yet, the payment page is still open.'
                                : 'If you have not paid yet, the payment page is still open. What you chose is being kept for you until it closes.'}
                        </p>
                    )}
                    {quote && <QuoteStanding quote={quote} />}
                    {cancelHref && (
                        <InlineConfirm
                            test="order-cancel"
                            open={cancelling}
                            onOpenChange={setCancelling}
                            question="Cancel this order? If you have not paid, nothing is charged, and what you chose is no longer kept for you."
                            lead="Changed your mind?"
                            ask="Cancel this order"
                            yes="Yes, cancel it"
                            no="Keep the order"
                            busy={busy}
                            working="Cancelling…"
                            doing={pending === 'cancel'}
                            onYes={cancelOrder}
                        />
                    )}
                </div>
            )}

            {(order.state === 'not-completed' || order.state === 'cancelled') &&
                cartHref && (
                    <MoreLink href={cartHref}>Back to your cart</MoreLink>
                )}

            {(order.state === 'not-completed' || order.state === 'cancelled') &&
                quote && <QuoteStanding quote={quote} />}

            {order.state === 'attention' && contactHref && (
                <MoreLink href={contactHref}>Write to Cornelia</MoreLink>
            )}

            {order.shipments && order.shipments.length > 0 && (
                <section
                    aria-labelledby="order-sent"
                    className="flex flex-col gap-2"
                >
                    <h2 id="order-sent" className="text-h4">
                        Sent
                    </h2>
                    <ul className="flex flex-col gap-1 text-body">
                        {order.shipments.map((shipment, index) => (
                            <li key={index} data-test="order-shipment">
                                {[
                                    shipment.sent,
                                    shipment.carrier,
                                    shipment.tracking
                                        ? `tracking number ${shipment.tracking}`
                                        : null,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            <section
                aria-labelledby="order-lines"
                className="flex flex-col gap-2"
            >
                <h2 id="order-lines" className="text-h4">
                    What was ordered
                </h2>
                <ul className="flex flex-col border-t border-border">
                    {order.lines.map((line, index) => (
                        <li
                            key={index}
                            data-test="order-line"
                            className="flex gap-4 border-b border-border py-4 sm:gap-5"
                        >
                            {pictured && (
                                <div className="flex size-20 shrink-0 items-center justify-center sm:size-24">
                                    {line.image && (
                                        <ArtworkImage
                                            image={{
                                                ...line.image,
                                                sizes: '96px',
                                            }}
                                            fit="contain"
                                        />
                                    )}
                                </div>
                            )}
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                {/* As in the cart: the price in a column of its own at the right. */}
                                <div className="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-4">
                                    <h3 className="text-body font-semibold wrap-anywhere">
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
                                    </h3>
                                    <p
                                        data-test="order-line-total"
                                        className="text-right text-body font-semibold whitespace-nowrap tabular-nums"
                                    >
                                        {line.total}
                                    </p>
                                </div>
                                <p className="text-small text-muted-foreground">
                                    {[
                                        line.detail,
                                        line.quantity > 1
                                            ? `${line.quantity} at ${line.unitPrice} each`
                                            : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                                {line.note && (
                                    <p
                                        data-test="order-line-note"
                                        className="text-small wrap-anywhere whitespace-pre-line text-muted-foreground"
                                    >
                                        Your note: {line.note}
                                    </p>
                                )}
                                {line.agreed && (
                                    <div
                                        data-test="order-line-agreed"
                                        className="flex flex-col gap-1 text-small wrap-anywhere whitespace-pre-line text-muted-foreground"
                                    >
                                        <p>{line.agreed.description}</p>
                                        {line.agreed.conditions && (
                                            <p>{line.agreed.conditions}</p>
                                        )}
                                    </div>
                                )}
                                {line.toMake && !line.declined && (
                                    <p className="text-small text-muted-foreground">
                                        {made
                                            ? 'Made for you.'
                                            : `Made for you, then sent.${line.leadTime ? ` ${line.leadTime}` : ''}`}
                                    </p>
                                )}
                                {line.declined && (
                                    <p className="text-small font-semibold">
                                        {line.toMake
                                            ? 'This could not be made.'
                                            : 'This could not be sent.'}
                                    </p>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
                <dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-2 pt-2 text-body">
                    <dt className="text-muted-foreground">Subtotal</dt>
                    <dd className="text-right">{order.totals.subtotal}</dd>
                    <dt className="text-muted-foreground">Shipping</dt>
                    <dd className="text-right">{order.totals.shipping}</dd>
                    {order.totals.tax && (
                        <>
                            <dt className="text-muted-foreground">Tax</dt>
                            <dd className="text-right">{order.totals.tax}</dd>
                        </>
                    )}
                    <dt className="border-t border-border pt-2 font-semibold">
                        Total
                    </dt>
                    <dd
                        data-test="order-total"
                        className="border-t border-border pt-2 text-right font-semibold"
                    >
                        {order.totals.total}
                    </dd>
                    {order.totals.refunded && (
                        <>
                            <dt className="text-muted-foreground">Refunded</dt>
                            <dd className="text-right">
                                {order.totals.refunded}
                            </dd>
                        </>
                    )}
                </dl>
            </section>

            {(order.sendTo || order.email) && (
                <Panel asChild variant="solid" className="p-6 sm:p-8 lg:p-8">
                    <section
                        aria-labelledby="order-send-to"
                        className="flex flex-col gap-3 text-body"
                    >
                        <h2 id="order-send-to" className="text-h4">
                            Where it is sent
                        </h2>
                        {order.sendTo && (
                            <address
                                data-test="order-address"
                                className="not-italic"
                            >
                                {order.sendTo.name && (
                                    <>
                                        {order.sendTo.name}
                                        <br />
                                    </>
                                )}
                                {order.sendTo.lines.map((line, index) => (
                                    <span key={index}>
                                        {line}
                                        <br />
                                    </span>
                                ))}
                            </address>
                        )}
                        {order.email && (
                            <p className="wrap-anywhere text-muted-foreground">
                                Email address given: {order.email}
                            </p>
                        )}
                        {order.confirmationSent && (
                            <p
                                data-test="order-confirmation-sent"
                                className="text-muted-foreground"
                            >
                                A confirmation was emailed to that address. If
                                you cannot find it, look in your spam folder.
                            </p>
                        )}
                        <p className="text-small text-muted-foreground">
                            Anyone who has the address of this page can see it.
                            Keep it to come back to your order.
                        </p>
                    </section>
                </Panel>
            )}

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

            {/* The one link she wants when a parcel is late. The order that
                is being looked into has its own, above. */}
            {contactHref && order.state !== 'attention' && (
                <p data-test="order-help" className="text-body">
                    Something not right?{' '}
                    <SiteLink
                        href={contactHref}
                        className={cn(linkStyle, 'underline')}
                    >
                        Write to Cornelia
                    </SiteLink>
                    .
                </p>
            )}

            <MoreLink href={galleryHref}>Go to the gallery</MoreLink>
        </PageFrame>
    );
}

/**
 * For an order begun from a quote, which never had a cart: where the
 * quote stands, and the way back to it. The quote's page is at an address
 * only its email holds (the site keeps no copy), so the way back is that
 * email.
 */
function QuoteStanding({ quote }: { quote: { openUntil: string | null } }) {
    return (
        <p data-test="order-quote" className="text-body">
            {quote.openUntil
                ? `Your quote from Cornelia stays open until ${quote.openUntil}. `
                : ''}
            The link in her email takes you back to your quote.
        </p>
    );
}

Order.layout = publicPage();
