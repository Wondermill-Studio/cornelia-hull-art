import {
    ExhibitionEmpty,
    ExhibitionGrid,
    ExhibitionHeader,
    exhibitionLayout,
    ExhibitionPage,
    ExhibitionTile,
    roomyExhibitionTileSizes,
} from '@/components/exhibition';
import { SeriesPrice } from '@/components/site/series-price';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import type { PublicLink, PublicPageProps, SeriesCard } from '@/types';

type MadeToOrderProps = PublicPageProps & {
    series: SeriesCard[];
    /**
     * Only with no series to show: where else to go. The gallery, and the
     * way to ask Cornelia for a piece if the site has one (the server
     * says which: MadeToOrderController).
     */
    elsewhere?: PublicLink[];
};

/**
 * How many series are one row of the list, for the footer under a short
 * one (ExhibitionPage): one on a phone, where every series has the whole
 * width, then two, then three.
 */
const oneRow = { phone: 1, tablet: 2, desktop: 3 };

/**
 * The width a tile's picture is drawn at, by the width of the window, when
 * there are fewer series than the grid has columns and the tiles stand
 * beside the page's words (below): for one series, from `lg`, half of what
 * the panel holds; for two, from `xl`, each half of two thirds of it.
 * Narrower, one series has the panel's whole width and two are two
 * columns across it, except on a phone, where every series has the whole
 * width (the grid is `roomy`: a series' tile carries a sentence, and two
 * to a phone's width made ribbons of them). Worked out as
 * exhibitionTileSizes is, from the same paddings (the panel is never
 * wider than 88rem), the 3rem between the words and the tiles, and the
 * grid's gap.
 */
const fewSizes: Record<1 | 2, string> = {
    1: [
        '(min-width: 1552px) 599px',
        '(min-width: 1024px) calc((100vw - 290px) / 2 - 32px)',
        '(min-width: 640px) calc(100vw - 178px)',
        'calc(100vw - 82px)',
    ].join(', '),
    2: [
        '(min-width: 1552px) 375px',
        '(min-width: 1280px) calc((100vw - 290px) / 3 - 39px)',
        '(min-width: 1024px) calc((100vw - 270px) / 2 - 32px)',
        '(min-width: 640px) calc((100vw - 160px) / 2 - 32px)',
        '(min-width: 506px) calc((100vw - 72px) / 2 - 24px)',
        'calc(100vw - 82px)',
    ].join(', '),
};

/**
 * Made to order: the series Cornelia makes pieces from when they are
 * asked for, in her order, as an exhibition beside the gallery
 * (components/exhibition): the same scenery, panel, grid and tiles, and a
 * series' photographs gone through inside its tile as a piece's are. Each
 * tile leads to the series' own page, where its styles are chosen.
 *
 * What is its own: one sentence under the title says what made to order
 * means, so no tile has to; a tile carries the series' own sentence, if
 * she wrote one, and what one costs, only while the shop is on
 * (SeriesPrice); and there are no filters while there are few series
 * (ExhibitionHeader's `controls` is where they would go).
 *
 * With one series or two, fewer than the grid's three columns, the tiles
 * stand beside the title and the sentence on a wide screen and are
 * larger, so that none is left alone in a wide panel; from three series
 * on the grid is under them, as the gallery's is under its line.
 *
 * With none (made to order is offered and no series is on the site yet,
 * or just now), the title and the sentence stay and the page says so in
 * one more, with a way on (ExhibitionEmpty). The menu does not lead here
 * then; this is for someone who kept the address.
 */
export default function MadeToOrder({ series, elsewhere }: MadeToOrderProps) {
    // Fewer series than the grid has columns: one, or two.
    const few = series.length === 1 ? 1 : series.length === 2 ? 2 : 0;
    const sizes = few ? fewSizes[few] : roomyExhibitionTileSizes;

    const header = <ExhibitionHeader title="Made to order" id="page-title" />;

    const intro = (
        <p
            data-test="made-to-order-intro"
            className="max-w-[34rem] text-lead text-pretty text-muted-foreground"
        >
            Pieces Cornelia makes by hand, one at a time, when you ask for one.
        </p>
    );

    if (series.length === 0) {
        return (
            <ExhibitionPage titleId="page-title" count={0} sparseUpTo={oneRow}>
                {header}
                {intro}
                <ExhibitionEmpty links={elsewhere}>
                    Nothing is being made to order just now.
                </ExhibitionEmpty>
            </ExhibitionPage>
        );
    }

    return (
        <ExhibitionPage
            titleId="page-title"
            count={series.length}
            sparseUpTo={oneRow}
        >
            <div
                className={cn(
                    'grid gap-6 lg:gap-8',
                    few === 1 && 'lg:grid-cols-2 lg:items-start lg:gap-12',
                    few === 2 && 'xl:grid-cols-3 xl:items-start xl:gap-12',
                )}
            >
                <div className="flex flex-col gap-6 lg:gap-8">
                    {header}
                    {intro}
                </div>

                <div className={cn(few === 2 && 'xl:col-span-2')}>
                    <ExhibitionGrid
                        aria-label="Made-to-order series"
                        columns={few || 3}
                        roomy
                    >
                        {series.map((one, index) => (
                            <div key={one.slug} data-test="series-card">
                                <ExhibitionTile
                                    href={one.href}
                                    title={one.title}
                                    image={{ ...one.image, sizes }}
                                    photos={one.photos}
                                    draggableImage={false}
                                    loading={index < 3 ? 'eager' : 'lazy'}
                                >
                                    {one.summary && (
                                        <p className="text-small text-muted-foreground">
                                            {one.summary}
                                        </p>
                                    )}
                                    <SeriesPrice
                                        price={one.price}
                                        byRequest={one.byRequest}
                                    />
                                </ExhibitionTile>
                            </div>
                        ))}
                    </ExhibitionGrid>
                </div>
            </div>
        </ExhibitionPage>
    );
}

MadeToOrder.layout = publicPage(exhibitionLayout);
