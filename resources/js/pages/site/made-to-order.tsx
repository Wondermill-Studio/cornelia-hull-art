import { ExhibitionTile } from '@/components/exhibition';
import { publicPage } from '@/layouts/public-layout';
import { PageMotion } from '@/motion';
import type { MotionHalf } from '@/motion';
import type { PublicPageProps, SeriesCard } from '@/types';

type MadeToOrderProps = PublicPageProps & {
    series: SeriesCard[];
};

const quietly: MotionHalf = { scale: 1, direction: 'up', distance: 'sm' };

/**
 * Made to order: the series Cornelia makes pieces from when they are
 * asked for, in her order. Each leads to its own page. A price is shown
 * only while the shop is on.
 */
export default function MadeToOrder({ series }: MadeToOrderProps) {
    return (
        <article
            aria-labelledby="page-title"
            className="flex flex-col gap-8 px-5 pt-12 pb-20 sm:px-10 lg:px-20 lg:pt-20"
        >
            <PageMotion className="flex max-w-3xl flex-col gap-4">
                <h1 id="page-title" className="text-h1 text-balance">
                    Made to order
                </h1>
                <p className="text-lead text-muted-foreground">
                    Pieces Cornelia makes by hand when you ask for one. Choose a
                    series to see what it comes in.
                </p>
            </PageMotion>

            <PageMotion order={1} enter={quietly}>
                <ul
                    aria-label="Made-to-order series"
                    className="grid grid-cols-1 items-start gap-6 sm:grid-cols-2 lg:grid-cols-3 lg:gap-8"
                >
                    {series.map((one, index) => (
                        <li
                            key={one.slug}
                            data-test="series-card"
                            className="flex flex-col gap-2"
                        >
                            <ExhibitionTile
                                href={one.href}
                                title={one.title}
                                image={{
                                    ...one.image,
                                    sizes: '(min-width: 1024px) 30vw, (min-width: 640px) 45vw, 92vw',
                                }}
                                loading={index < 3 ? 'eager' : 'lazy'}
                            >
                                {one.price && (
                                    <span className="text-small font-semibold">
                                        {one.price}
                                    </span>
                                )}
                            </ExhibitionTile>
                            {one.summary && (
                                <p className="px-1 text-small text-muted-foreground">
                                    {one.summary}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            </PageMotion>
        </article>
    );
}

MadeToOrder.layout = publicPage({
    transition: { preset: 'rise', scope: 'parts' },
});
