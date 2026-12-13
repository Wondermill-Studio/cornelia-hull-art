import { cn } from '@/lib/utils';
import type { OriginalFlag, PrintFlag } from '@/types';

/**
 * What is said about the original, in words: "Original: $85", "Original:
 * on hold" or "Sold". With the shop off no price is sent, and one that is
 * for sale reads "Original available".
 */
export function originalWords(flag: OriginalFlag): string {
    if (flag.state === 'sold') {
        return 'Sold';
    }

    if (flag.state === 'on-hold') {
        return 'Original: on hold';
    }

    return flag.price ? `Original: ${flag.price}` : 'Original available';
}

/** "Print: $15", or "Print: from $15" when the sizes differ in price. */
export function printWords(flag: PrintFlag): string {
    return `Print: ${flag.from ? 'from ' : ''}${flag.price}`;
}

type CommerceFlagsProps = {
    original?: OriginalFlag;
    print?: PrintFlag;
    /** `card` (default): small, in a list. `page`: body size, on the piece's own page. */
    size?: 'card' | 'page';
    className?: string;
};

/**
 * What can be bought of a piece, as two quiet, independent notes: one for
 * the original and one for prints. Either is left out when there is
 * nothing to say: a piece that is shown only has no note for the original,
 * and one with no print on offer has none for prints.
 *
 * The server decides all of it (App\Site\PublicPresenter); this only puts
 * it into words. Plain text in token colours, so it sits quietly on a tile
 * in every theme.
 */
export function CommerceFlags({
    original,
    print,
    size = 'card',
    className,
}: CommerceFlagsProps) {
    if (!original && !print) {
        return null;
    }

    const quiet = 'text-muted-foreground';
    const value = 'font-semibold text-foreground';

    return (
        <div
            data-test="commerce-flags"
            className={cn(
                'flex flex-wrap items-baseline gap-x-4 gap-y-1',
                size === 'card' ? 'text-small' : 'text-body',
                className,
            )}
        >
            {original && (
                <span
                    data-flag="original"
                    data-state={original.state}
                    className={quiet}
                >
                    {original.state === 'sold' ? (
                        <span className="text-caption font-semibold tracking-caps uppercase">
                            Sold
                        </span>
                    ) : original.state === 'available' && original.price ? (
                        <>
                            Original:{' '}
                            <span className={value}>{original.price}</span>
                        </>
                    ) : (
                        originalWords(original)
                    )}
                </span>
            )}
            {print && (
                <span data-flag="print" className={quiet}>
                    Print: {print.from && 'from '}
                    <span className={value}>{print.price}</span>
                </span>
            )}
        </div>
    );
}
