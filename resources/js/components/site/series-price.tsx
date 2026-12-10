import { cn } from '@/lib/utils';

type SeriesPriceProps = {
    /** As the server writes it, only while the shop is on: "$85" or "From $85". */
    price?: string;
    className?: string;
};

/**
 * What a list says of a made-to-order series under its title: what one
 * costs, as a quiet note in the manner of a piece's (CommerceFlags), the
 * amount alone standing out. Nothing while the shop is off.
 *
 * A series has no stock and is never "sold", so there is no state to flag
 * beside it. The server decides the price and its words
 * (App\Site\PublicPresenter::seriesCard()).
 */
export function SeriesPrice({ price, className }: SeriesPriceProps) {
    if (!price) {
        return null;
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
        </span>
    );
}
