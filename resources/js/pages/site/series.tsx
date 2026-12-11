import { Link, router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useId, useRef, useState } from 'react';
import { RichTextContent } from '@/components/rich-text/rich-text-content';
import { pressName } from '@/components/site/add-to-cart';
import { BusyLabel } from '@/components/site/busy-label';
import { ArtworkViewer } from '@/components/site/artwork-viewer';
import { pageMeasure } from '@/components/site/page-measure';
import { Eyebrow } from '@/components/site/eyebrow';
import { NoteField, noteLength } from '@/components/site/note-field';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { PageMotion, useOwnPage } from '@/motion';
import type { MotionHalf } from '@/motion';
import type { PublicLink, PublicPageProps, SeriesDetail } from '@/types';

type SeriesProps = PublicPageProps & {
    series: SeriesDetail;
    breadcrumbs: PublicLink[];
    /** The request form of a series Cornelia agrees first, while the shop is on. */
    requestHref: string | null;
    /** Said once after "Add to cart": what is in the cart now, and the way to it. */
    added?: { message: string; href: string } | null;
    /** With nothing to buy or ask for here (the shop is off): the Contact page. */
    askHref: string | null;
};

/* As on a piece's page: the picture grows into place, the words rise after it. */
const quietly: MotionHalf = { scale: 1, direction: 'up', distance: 'sm' };

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

const pill = cn(
    'inline-flex min-h-11 items-center gap-1.5 rounded-full px-4.5 py-2.5 text-small font-semibold whitespace-nowrap transition-colors',
    focusRing,
);

type Refusals = Partial<Record<'cart' | 'quantity' | 'style' | 'note', string>>;

/**
 * One made-to-order series: its photographs with their views and zoom,
 * the styles it comes in, and whatever Cornelia wrote about it.
 *
 * A style is chosen by following its link, so the choice is in the
 * page's address (`?style=pig`): it can be linked to, survives a reload
 * and works without scripts. The server puts that style's photographs
 * first and its first as the main picture; every other photograph can
 * still be looked at. With scripts the visit keeps the page where it is,
 * and what she has typed.
 *
 * The price, the note and "Add to cart" are there only when a piece can
 * be bought now (`series.cart`): the shop is on and the series is bought
 * directly. A series Cornelia agrees first has a way to ask instead; with
 * the shop off the page shows the work and nothing to buy.
 */
export default function Series({
    series,
    breadcrumbs,
    requestHref,
    added,
    askHref,
}: SeriesProps) {
    const refused = (useOwnPage().props.errors ?? {}) as Refusals;
    const styles = series.styles ?? [];
    const chosen = styles.find((style) => style.chosen);
    // Whether choosing a style leads to anything here: adding to a cart,
    // or asking for one. Otherwise the styles are simply shown.
    const toChoose = Boolean(series.cart || (series.byRequest && requestHref));
    // Whether she has chosen a style on this visit: only then does the
    // picture fade in as it changes, and is the change said aloud.
    const [changed, setChanged] = useState(false);

    return (
        <>
            <PageMotion order={1} enter={quietly}>
                <nav
                    aria-label="Breadcrumb"
                    className={cn(
                        pageMeasure,
                        'px-5 pt-6 text-small text-muted-foreground sm:px-10 lg:px-20',
                    )}
                >
                    <ol className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        {breadcrumbs.map((crumb) => (
                            <li
                                key={crumb.href}
                                className="flex items-center gap-2"
                            >
                                <SiteLink
                                    href={crumb.href}
                                    className={linkStyle}
                                >
                                    {crumb.label}
                                </SiteLink>
                                <span aria-hidden="true">/</span>
                            </li>
                        ))}
                        <li aria-current="page" className="text-foreground">
                            {series.title}
                        </li>
                    </ol>
                </nav>
            </PageMotion>

            <article
                aria-labelledby="series-title"
                className={cn(
                    pageMeasure,
                    'grid gap-10 px-5 pt-6 pb-16 sm:px-10 lg:grid-cols-12 lg:gap-10 lg:px-20 lg:pt-10',
                )}
            >
                <PageMotion className="lg:col-span-7">
                    <ArtworkViewer
                        // A style chosen: its photographs are first, so the
                        // viewer starts again at the first of them.
                        key={series.style ?? ''}
                        views={series.views}
                        title={series.title}
                        viewsLabel="Photographs of this series"
                        arriving={changed}
                    />
                </PageMotion>

                <PageMotion
                    order={1}
                    enter={quietly}
                    className="flex flex-col gap-6 lg:col-span-5 lg:pt-3"
                >
                    <div className="flex flex-col gap-3">
                        <Eyebrow>Made to order</Eyebrow>
                        <h1 id="series-title" className="text-h1 text-balance">
                            {series.title}
                        </h1>
                        {series.summary && (
                            <p className="text-lead text-muted-foreground">
                                {series.summary}
                            </p>
                        )}
                    </div>

                    {styles.length > 0 && (
                        <nav
                            aria-label="Styles"
                            data-test="style-chooser"
                            className="flex flex-col gap-3"
                        >
                            <h2 className="text-small font-semibold">
                                {chosen
                                    ? `Style: ${chosen.label}`
                                    : toChoose
                                      ? 'Choose a style'
                                      : 'Styles'}
                            </h2>
                            <ul className="flex flex-wrap gap-2.5">
                                {styles.map((style) => (
                                    <li key={style.value}>
                                        <Link
                                            href={style.href}
                                            // The same page with another
                                            // style: it stays where it is,
                                            // with what she typed, and Back
                                            // leaves the series.
                                            preserveState
                                            preserveScroll
                                            replace
                                            onClick={() => setChanged(true)}
                                            aria-current={
                                                style.chosen
                                                    ? 'true'
                                                    : undefined
                                            }
                                            className={cn(
                                                pill,
                                                style.chosen
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'bg-secondary text-secondary-foreground underline-offset-4 hover:underline',
                                            )}
                                        >
                                            {style.label}
                                            {style.price && (
                                                <span className="tabular-nums">
                                                    · {style.price}
                                                </span>
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                            <p
                                role="alert"
                                data-test="style-error"
                                className="text-body font-semibold text-destructive-foreground"
                            >
                                {refused.style}
                            </p>
                            <p role="status" className="sr-only">
                                {changed && chosen
                                    ? `${chosen.label} chosen. Its photographs are shown first.`
                                    : ''}
                            </p>
                        </nav>
                    )}

                    {(series.price || series.leadTime || series.cart) && (
                        <div className="flex flex-col gap-1">
                            {series.price && (
                                <p
                                    data-test="series-price"
                                    className="text-body font-semibold"
                                >
                                    {series.price}
                                </p>
                            )}
                            {(series.cart || series.leadTime) && (
                                <p className="text-small text-muted-foreground">
                                    {series.cart
                                        ? 'Made for you after you order, then sent. '
                                        : ''}
                                    {series.leadTime}
                                </p>
                            )}
                        </div>
                    )}

                    {series.cart && (
                        <OrderForm
                            series={series}
                            cart={series.cart}
                            refused={refused}
                            added={added ?? null}
                        />
                    )}

                    {series.byRequest && requestHref && (
                        <div
                            data-test="series-by-request"
                            className="flex flex-col items-start gap-4 rounded-tile border border-border bg-card p-4 text-card-foreground sm:p-5"
                        >
                            <p className="text-body">
                                Cornelia agrees each piece from this series with
                                you before anything is paid. Tell her what you
                                would like, and she will write back with a
                                quote.
                            </p>
                            <Button
                                asChild
                                size="lg"
                                className="text-small tracking-caps uppercase"
                            >
                                <SiteLink href={requestHref}>
                                    Ask for one
                                </SiteLink>
                            </Button>
                        </div>
                    )}

                    {series.description && (
                        <RichTextContent html={series.description} />
                    )}

                    {askHref && !toChoose && (
                        <div className="border-t border-border pt-5">
                            <Button
                                asChild
                                variant="outline"
                                size="lg"
                                className="text-small tracking-caps uppercase"
                            >
                                <SiteLink href={askHref}>
                                    Ask about this series
                                </SiteLink>
                            </Button>
                        </div>
                    )}
                </PageMotion>
            </article>
        </>
    );
}

Series.layout = publicPage({
    transition: { preset: 'reveal', scope: 'parts' },
});

/**
 * How many, the note, and "Add to cart": an ordinary form post that names
 * the series by its address and the style by the name the page's address
 * gives it; never a price, never a record's number. The answer (what is
 * in the cart now, or why not) arrives with the page's props, and what
 * she typed stays until it has been taken.
 */
function OrderForm({
    series,
    cart,
    refused,
    added,
}: {
    series: SeriesDetail;
    cart: NonNullable<SeriesDetail['cart']>;
    refused: Refusals;
    added: { message: string; href: string } | null;
}) {
    const id = useId();
    const [quantity, setQuantity] = useState('1');
    const [note, setNote] = useState('');
    const [sending, setSending] = useState(false);
    // Said by the page itself, before anything is sent.
    const [own, setOwn] = useState<Refusals>({});
    const answer = useRef<HTMLDivElement>(null);
    // Two presses in one moment are one press (as on a piece's page).
    const inFlight = useRef(false);
    const needsStyle = (series.styles?.length ?? 0) > 0 && !series.style;
    const styleError = own.style ?? undefined;
    const noteError = own.note ?? refused.note;
    const refusal = refused.cart ?? refused.quantity;

    const add = (event: FormEvent) => {
        event.preventDefault();

        if (sending) {
            return;
        }

        if (needsStyle) {
            setOwn({ style: 'Please choose a style first.' });

            return;
        }

        if (cart.note && noteLength(note) > cart.note.max) {
            setOwn({
                note: `Please keep your note to ${cart.note.max} characters or fewer.`,
            });

            return;
        }

        setOwn({});

        if (inFlight.current) {
            return;
        }

        inFlight.current = true;

        router.post(
            cart.href,
            {
                press: pressName(),
                series: series.slug,
                ...(series.style ? { style: series.style } : {}),
                quantity: quantity.trim(),
                ...(cart.note ? { note } : {}),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSending(true),
                onFinish: () => {
                    inFlight.current = false;
                    setSending(false);
                },
                // Taken: the form is ready for another.
                onSuccess: (page) => {
                    if (Object.keys(page.props.errors ?? {}).length === 0) {
                        setNote('');
                        setQuantity('1');
                    }
                },
            },
        );
    };

    return (
        <form
            noValidate
            onSubmit={add}
            data-test="series-order-form"
            className="flex flex-col gap-4 border-t border-border pt-5"
        >
            {cart.note && (
                <NoteField
                    id={`${id}-note`}
                    prompt={cart.note.prompt}
                    value={note}
                    onChange={(value) => {
                        setNote(value);
                        setOwn({});
                    }}
                    max={cart.note.max}
                    error={noteError}
                />
            )}

            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-1">
                    <Label htmlFor={`${id}-quantity`} className="text-small">
                        How many
                    </Label>
                    <Input
                        id={`${id}-quantity`}
                        name="quantity"
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={cart.quantityMax}
                        value={quantity}
                        onChange={(event) => setQuantity(event.target.value)}
                        aria-invalid={refused.quantity ? true : undefined}
                        aria-describedby={
                            refused.quantity ? `${id}-refusal` : undefined
                        }
                        className="h-11 w-20 bg-background text-body md:text-body"
                    />
                </div>
                <Button
                    type="submit"
                    size="lg"
                    disabled={sending}
                    className="text-small tracking-caps uppercase"
                >
                    <BusyLabel busy={sending} working="Adding…">
                        <span>
                            Add <span className="sr-only">{series.title} </span>
                            to cart
                        </span>
                    </BusyLabel>
                </Button>
            </div>

            <div
                ref={answer}
                data-test="cart-answer"
                className="flex min-h-6 flex-col gap-1 text-body"
            >
                <p
                    id={`${id}-refusal`}
                    role="alert"
                    className="font-semibold text-destructive-foreground"
                >
                    {styleError ?? refusal}
                </p>
                <p role="status">
                    {added && !refusal && !styleError && !noteError && (
                        <>
                            {added.message}{' '}
                            <SiteLink
                                href={added.href}
                                className={cn(linkStyle, 'underline')}
                            >
                                See your cart
                            </SiteLink>
                        </>
                    )}
                </p>
            </div>
        </form>
    );
}
