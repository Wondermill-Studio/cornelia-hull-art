import { useState } from 'react';
import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import { FilterPills } from '@/components/site/filter-pills';
import { cn } from '@/lib/utils';
import type { ArtworkImageData } from '@/types';

type Face = {
    image: ArtworkImageData;
    /** Short name of the face, e.g. "Eagle face". */
    label: string;
};

type TurnItOverProps = {
    front: Face;
    reverse: Face;
    /** Accessible name of the face switcher. */
    label?: string;
    className?: string;
};

/**
 * A face's name under its photograph, only where both faces show: in a
 * narrow space the pills name them.
 */
const faceName =
    'mt-3 hidden text-center text-caption text-muted-foreground @md:block';

/**
 * Two faces of one piece, each its photograph in a square of the same
 * size, covering it at its own proportions (the owner's choice, `D-274`):
 * never her thumbnail's crop, and never masked (`mask={false}`). The
 * photograph itself is untouched; only the square shows less of it. With
 * room for both (28rem of its container) they stand side by side, each
 * with its name under it so that they read as two faces of one piece and
 * not as two pieces; in a narrow space one shows at a time, with a pair
 * of pills that carry the same names to turn the piece over.
 */
export function TurnItOver({
    front,
    reverse,
    label = 'Show a face of this piece',
    className,
}: TurnItOverProps) {
    const [shown, setShown] = useState<'front' | 'reverse'>('front');

    return (
        <div className={cn('@container', className)}>
            <div className="flex flex-col items-center gap-5">
                <div className="grid w-full items-end gap-6 @md:grid-cols-2">
                    <figure
                        className={cn(
                            shown !== 'front' && 'hidden @md:block',
                            'motion-safe:animate-in motion-safe:ease-standard motion-safe:animation-duration-base motion-safe:fade-in-0',
                        )}
                    >
                        <ArtworkThumbnail
                            thumbnail={front.image}
                            aspect={1}
                            mask={false}
                        />
                        <figcaption className={faceName}>
                            {front.label}
                        </figcaption>
                    </figure>
                    <figure
                        className={cn(
                            shown !== 'reverse' && 'hidden @md:block',
                            'motion-safe:animate-in motion-safe:ease-standard motion-safe:animation-duration-base motion-safe:fade-in-0',
                        )}
                    >
                        <ArtworkThumbnail
                            thumbnail={reverse.image}
                            aspect={1}
                            mask={false}
                        />
                        <figcaption className={faceName}>
                            {reverse.label}
                        </figcaption>
                    </figure>
                </div>
                <FilterPills
                    label={label}
                    value={shown}
                    onValueChange={(value) =>
                        setShown(value === 'reverse' ? 'reverse' : 'front')
                    }
                    options={[
                        { value: 'front', label: front.label },
                        { value: 'reverse', label: reverse.label },
                    ]}
                    className="@md:hidden"
                />
            </div>
        </div>
    );
}
