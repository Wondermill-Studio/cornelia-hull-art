import { FlipHorizontal2, Star } from 'lucide-react';
import { cn } from '@/lib/utils';

export type PieceFlagKind = 'featured' | 'turn-it-over';

export type PieceFlagProps = {
    kind: PieceFlagKind;
    className?: string;
};

const flags = {
    featured: { icon: Star, label: 'Featured' },
    'turn-it-over': { icon: FlipHorizontal2, label: 'Turn it over' },
} as const;

/**
 * A mark on a piece that says where on the home page she has put it: the
 * Featured section, or the pieces "Turn it over" chooses from. In words
 * with an icon, never colour alone, and drawn apart from <StatusLabel>:
 * a flag says what she chose for the piece, not where the piece stands.
 *
 *     <PieceFlag kind="featured" />
 *     <PieceFlag kind="turn-it-over" />
 */
export function PieceFlag({ kind, className }: PieceFlagProps) {
    const { icon: Icon, label } = flags[kind];

    return (
        <span
            data-slot="piece-flag"
            data-flag={kind}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border border-primary bg-accent px-3 py-1 text-sm font-medium whitespace-nowrap text-accent-foreground',
                className,
            )}
        >
            <Icon aria-hidden="true" className="size-4" />
            {label}
        </span>
    );
}
