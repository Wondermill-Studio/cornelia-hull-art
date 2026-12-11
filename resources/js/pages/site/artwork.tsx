import { Fragment } from 'react';
import { RichTextContent } from '@/components/rich-text/rich-text-content';
import { AddToCart } from '@/components/site/add-to-cart';
import { ArtworkCard } from '@/components/site/artwork-card';
import { ArtworkViewer } from '@/components/site/artwork-viewer';
import { pageMeasure } from '@/components/site/page-measure';
import { CommerceFlags } from '@/components/site/commerce-flags';
import { Eyebrow } from '@/components/site/eyebrow';
import { PrintPurchase } from '@/components/site/print-purchase';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { PageMotion, useOwnPage } from '@/motion';
import type { MotionHalf } from '@/motion';
import type {
    PieceCard,
    PieceDetail,
    PublicLink,
    PublicPageProps,
} from '@/types';

type ArtworkProps = PublicPageProps & {
    piece: PieceDetail;
    breadcrumbs: PublicLink[];
    related: { title: string; href: string; pieces: PieceCard[] };
    /** The Contact form with this piece attached, when Contact is on the site. */
    askHref: string | null;
    /** Said once after "Add to cart": what is in the cart now, and the way to it. */
    added?: { message: string; href: string } | null;
};

/*
 * The page's `reveal` is for the picture: it grows a little into place.
 * The words around it only rise quietly, after it.
 */
const quietly: MotionHalf = { scale: 1, direction: 'up', distance: 'sm' };

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

/**
 * One piece: the picture with its views and zoom, then whatever is known
 * about it. A detail she has not recorded is not shown at all.
 *
 * What can be bought is said as in the gallery (CommerceFlags): "Original:
 * $85", "Original: on hold" or "Sold", and "Print: from $15". A piece that
 * is shown only says nothing about its original.
 *
 * Prices, and the buttons, are there only while the shop is on, and only
 * for what the server says can be bought now (`piece.canBuy`, each print's
 * `canBuy`). The original keeps the main "Add to cart"; prints are behind
 * "Buy a print", which opens their panel in place (PrintPurchase), whether
 * or not the original can be bought. When no print can be bought (the shop
 * is off, or every size is sold out) the sizes are only listed.
 */
/*
 * The strip of related pieces where it is one line of four (from `md`):
 * each card's picture and its words sit on two rows shared by the whole
 * line (subgrid), the picture at the foot of its row. So the pictures
 * stand on one line and the titles start on one line, however tall a
 * picture is and however far a title runs. A browser without subgrid
 * stacks each card as before; on a phone the cards are as they were.
 */
const sharedRows = 'md:row-span-2 md:grid md:grid-rows-subgrid md:gap-y-0';
const cardOnSharedRows = cn(
    sharedRows,
    'md:[&>figure]:row-span-2 md:[&>figure]:grid md:[&>figure]:grid-rows-subgrid',
    'md:[&>figure>:first-child]:self-end',
);

export default function Artwork({
    piece,
    breadcrumbs,
    related,
    askHref,
    added,
}: ArtworkProps) {
    const refused = useOwnPage().props.errors as
        | Partial<Record<'cart' | 'quantity', string>>
        | undefined;
    // How many prints is answered at that field, inside the print panel;
    // anything else about the cart is answered under the buttons.
    const refusal = refused?.cart;
    const cart = piece.cart;
    const prints = piece.prints ?? [];
    const printsToBuy = cart !== undefined && prints.some((p) => p.canBuy);
    const details: [string, string][] = (
        [
            ['Year', piece.year],
            ['Medium', piece.medium],
            ['Support', piece.support],
            ['Size', piece.dimensions],
        ] as [string, string | undefined][]
    ).filter((detail): detail is [string, string] => Boolean(detail[1]));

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
                            {piece.title}
                        </li>
                    </ol>
                </nav>
            </PageMotion>

            <article
                aria-labelledby="piece-title"
                className={cn(
                    pageMeasure,
                    'grid gap-10 px-5 pt-6 pb-16 sm:px-10 lg:grid-cols-12 lg:gap-10 lg:px-20 lg:pt-10',
                )}
            >
                <PageMotion className="lg:col-span-7">
                    <ArtworkViewer views={piece.views} title={piece.title} />
                </PageMotion>

                <PageMotion
                    order={1}
                    enter={quietly}
                    className="flex flex-col gap-6 lg:col-span-5 lg:pt-3"
                >
                    <div className="flex flex-col gap-3">
                        {piece.collection && (
                            <Eyebrow>{piece.collection.label}</Eyebrow>
                        )}
                        <h1 id="piece-title" className="text-h1 text-balance">
                            {piece.title}
                        </h1>
                        {piece.summary && (
                            <p className="text-lead text-muted-foreground">
                                {piece.summary}
                            </p>
                        )}
                    </div>

                    <CommerceFlags
                        size="page"
                        original={piece.original}
                        print={piece.printFlag}
                    />

                    {cart && piece.canBuy && (
                        <AddToCart
                            href={cart.href}
                            piece={piece.slug}
                            what={piece.title}
                        />
                    )}

                    {cart && printsToBuy && (
                        <PrintPurchase
                            href={cart.href}
                            piece={piece.slug}
                            title={piece.title}
                            prints={prints}
                            quantityMax={cart.quantityMax}
                            quantityError={refused?.quantity}
                        />
                    )}

                    {cart && (
                        <div
                            data-test="cart-answer"
                            // With nothing to say it takes no room, and the
                            // gap above it is taken back: the buying
                            // buttons and the details then keep the page's
                            // one step between them.
                            className={cn(
                                'flex flex-col gap-1 text-body',
                                '[&:not(:has(p:not(:empty)))]:-mt-6 [&:not(:has(p:not(:empty)))]:gap-0',
                            )}
                        >
                            <p
                                role="alert"
                                className="font-semibold text-destructive-foreground"
                            >
                                {refusal}
                            </p>
                            <p role="status">
                                {added && !refusal && !refused?.quantity && (
                                    <>
                                        {added.message}{' '}
                                        <SiteLink
                                            href={added.href}
                                            className={cn(
                                                linkStyle,
                                                'underline',
                                            )}
                                        >
                                            See your cart
                                        </SiteLink>
                                    </>
                                )}
                            </p>
                        </div>
                    )}

                    {piece.description && (
                        <RichTextContent html={piece.description} />
                    )}

                    {(details.length > 0 ||
                        piece.collection ||
                        (piece.subjects?.length ?? 0) > 0) && (
                        <dl className="grid grid-cols-[minmax(7rem,auto)_1fr] gap-x-6 gap-y-2.5 border-t border-border pt-5 text-body">
                            {piece.collection && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Collection
                                    </dt>
                                    <dd>
                                        <SiteLink
                                            href={piece.collection.href}
                                            className={linkStyle}
                                        >
                                            {piece.collection.label}
                                        </SiteLink>
                                    </dd>
                                </>
                            )}
                            {piece.subjects && piece.subjects.length > 0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        {piece.subjects.length === 1
                                            ? 'Subject'
                                            : 'Subjects'}
                                    </dt>
                                    <dd>
                                        <ul className="flex flex-wrap gap-x-3 gap-y-1">
                                            {piece.subjects.map((subject) => (
                                                <li key={subject.href}>
                                                    <SiteLink
                                                        href={subject.href}
                                                        className={linkStyle}
                                                    >
                                                        {subject.label}
                                                    </SiteLink>
                                                </li>
                                            ))}
                                        </ul>
                                    </dd>
                                </>
                            )}
                            {details.map(([label, value]) => (
                                <Fragment key={label}>
                                    <dt className="text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd>{value}</dd>
                                </Fragment>
                            ))}
                        </dl>
                    )}

                    {prints.length > 0 && !printsToBuy && (
                        <section
                            aria-labelledby="prints-title"
                            className="flex flex-col gap-3 border-t border-border pt-5"
                        >
                            <h2 id="prints-title" className="text-h4">
                                Prints
                            </h2>
                            <ul className="flex flex-col gap-1.5 text-body">
                                {prints.map((print) => (
                                    <li
                                        key={print.label}
                                        className="flex flex-wrap justify-between gap-x-4"
                                    >
                                        <span>{print.label}</span>
                                        {(print.soldOut || print.price) && (
                                            <span className="text-muted-foreground">
                                                {print.soldOut
                                                    ? 'Sold out'
                                                    : print.price}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    {askHref && (
                        <div className="border-t border-border pt-5">
                            <Button
                                asChild
                                variant="outline"
                                size="lg"
                                className="text-small tracking-caps uppercase"
                            >
                                <SiteLink href={askHref}>
                                    Ask about this piece
                                </SiteLink>
                            </Button>
                        </div>
                    )}
                </PageMotion>
            </article>

            {related.pieces.length > 0 && (
                <PageMotion order={2} enter={quietly}>
                    <section
                        aria-labelledby="related-title"
                        className={cn(
                            pageMeasure,
                            'flex flex-col gap-6 px-5 pb-20 sm:px-10 lg:px-20',
                        )}
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-4 border-t border-foreground pt-4">
                            <h2 id="related-title" className="text-h3">
                                {related.title}
                            </h2>
                            <MoreLink href={related.href}>
                                See them all
                            </MoreLink>
                        </div>
                        <ul className="grid grid-cols-2 items-start gap-5 md:grid-cols-4 md:items-stretch md:gap-8">
                            {related.pieces.map((card) => (
                                <li key={card.slug} className={sharedRows}>
                                    <ArtworkCard
                                        className={cardOnSharedRows}
                                        href={card.href}
                                        title={card.title}
                                        image={{
                                            ...card.image,
                                            sizes: '(min-width: 768px) 22vw, 45vw',
                                        }}
                                        medium={card.medium}
                                        year={card.year}
                                        surface="plain"
                                    />
                                </li>
                            ))}
                        </ul>
                    </section>
                </PageMotion>
            )}
        </>
    );
}

Artwork.layout = publicPage({
    transition: { preset: 'reveal', scope: 'parts' },
});
