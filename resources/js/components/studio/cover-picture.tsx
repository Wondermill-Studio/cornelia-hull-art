import { ImageIcon } from 'lucide-react';
import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import { cn } from '@/lib/utils';
import type { CoverPiece } from '@/types';

/** The small square a piece is known by; its place is kept without one. */
export function CoverPicture({
    piece,
    className,
}: {
    piece: CoverPiece | null;
    className?: string;
}) {
    return (
        <span
            data-slot="cover-picture"
            className={cn(
                'flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted',
                className,
            )}
        >
            {piece?.picture ? (
                <ArtworkThumbnail
                    thumbnail={piece.picture}
                    aspect={1}
                    mask={false}
                    sizes="64px"
                />
            ) : (
                <ImageIcon
                    aria-hidden="true"
                    className="size-5 text-muted-foreground"
                />
            )}
        </span>
    );
}
