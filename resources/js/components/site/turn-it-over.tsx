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
 * Two faces of one piece, each a whole photograph: never her thumbnail's
 * crop, and never masked (`mask={false}`). With room for both (28rem of its container)
 * they stand side by side, the reverse a little smaller; in a narrow space
 * one shows at a time, with a pair of pills to turn the piece over.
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
                    <div
                        className={cn(
                            shown !== 'front' && 'hidden @md:block',
                            'motion-safe:animate-in motion-safe:ease-standard motion-safe:animation-duration-base motion-safe:fade-in-0',
                        )}
                    >
                        <ArtworkThumbnail
                            thumbnail={front.image}
                            mask={false}
                        />
                    </div>
                    <div
                        className={cn(
                            shown !== 'reverse' && 'hidden @md:block',
                            'motion-safe:animate-in motion-safe:ease-standard motion-safe:animation-duration-base motion-safe:fade-in-0 @md:w-[82%]',
                        )}
                    >
                        <ArtworkThumbnail
                            thumbnail={reverse.image}
                            mask={false}
                        />
                    </div>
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
