import { cn } from '@/lib/utils';

type SeriesPriceProps = {
    /** As the server writes it, only while the shop is on: "$85" or "From $85". */
    price?: string;
    /**
     * A piece of the series is asked for and quoted, not put in a cart
     * (only sent while the shop is on).
     */
    byRequest?: boolean;
    className?: string;
};

/**
 * What a list says of a made-to-order series under its title: what one
 * costs, as a quiet note in the manner of a piece's (CommerceFlags), the
 * amount alone standing out. A series whose pieces are asked for, not put
 * in a cart, says so after the price in the same quiet words ("From $30 ·
 * by request"), or in the price's place when she gave none ("Price by
 * request"); one bought directly says nothing more. Nothing at all while
 * the shop is off.
 *
 * A series has no stock and is never "sold", so there is no state to flag
 * beside it. The server decides the price, its words and how the series
 * is bought (App\Site\PublicPresenter::seriesCard()).
 */
export function SeriesPrice({ price, byRequest, className }: SeriesPriceProps) {
    if (!price && !byRequest) {
        return null;
    }

    if (!price) {
        return (
            <span
                data-test="series-card-price"
                className={cn('text-small text-muted-foreground', className)}
            >
                Price by request
            </span>
        );
    }

    // "From $85": the amount is the value, as in "Print: from $15".
    const from = price.startsWith('From ') ? 'From ' : '';

    return (
        <span
            data-test="series-card-price"
            className={cn('text-small text-muted-foreground', className)}
        >
            {from}
            <span className="font-semibold text-foreground">
                {price.slice(from.length)}
            </span>
            {byRequest && ' · by request'}
        </span>
    );
}
