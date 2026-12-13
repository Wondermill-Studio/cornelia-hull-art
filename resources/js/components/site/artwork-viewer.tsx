import * as DialogPrimitive from '@radix-ui/react-dialog';
import { Maximize2, X } from 'lucide-react';
import { useRef, useState } from 'react';
import type { KeyboardEvent, MouseEvent } from 'react';
import { ArtworkImage } from '@/components/site/artwork-image';
import { focusRing } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { PublicImage } from '@/types';

type ArtworkViewerProps = {
    /** The piece's views in order; the first is shown first. */
    views: PublicImage[];
    /** The piece's title, to name the views and the zoomed picture. */
    title: string;
    /** The accessible name of the choice of views. */
    viewsLabel?: string;
    /**
     * The first picture fades in as it arrives: for a viewer put in place
     * of another on the same page (a series' page when a style is chosen).
     */
    arriving?: boolean;
    className?: string;
};

/**
 * The line under the picture: the caption she wrote for visitors, and
 * which view of how many when there is more than one. A photograph
 * without a caption says only its place ("View 2 of 4"), and a piece's
 * only photograph says nothing. Her working labels stay in the studio
 * and are never sent here (D-241).
 */
function captionLine(view: PublicImage, index: number, count: number): string {
    if (count < 2) {
        return view.caption ?? '';
    }

    return view.caption
        ? `${view.caption} · view ${index + 1} of ${count}`
        : `View ${index + 1} of ${count}`;
}

/**
 * The artwork page's picture: one view of the piece, whole and as large as
 * fits (never larger than the photograph itself), a choice of views by
 * their place ("View 2", with its caption read out too when it has one),
 * and "Zoom in" to the largest size.
 *
 * The views are a radio group: Tab reaches the chosen one, the arrow keys,
 * Home and End choose another. "Zoom in" is a link to the largest file,
 * so it works without scripts; with them it opens the picture in a dialog
 * at its full size, to be scrolled around, and Escape closes it.
 */
export function ArtworkViewer({
    views,
    title,
    viewsLabel = 'Views of this piece',
    arriving = false,
    className,
}: ArtworkViewerProps) {
    const [chosen, setChosen] = useState(0);
    // Whether she has chosen a view: only then does a picture fade in.
    const [switched, setSwitched] = useState(arriving);
    const [zoomed, setZoomed] = useState(false);
    const buttons = useRef<(HTMLButtonElement | null)[]>([]);
    const zoomLink = useRef<HTMLAnchorElement>(null);
    const zoomRegion = useRef<HTMLDivElement | null>(null);
    // The size the full picture had when the dialog was put on its middle
    // (forgotten each time it is opened), so that it is done once for each
    // size and never again after she has scrolled.
    const centredAt = useRef<string | null>(null);
    const view = views[chosen] ?? views[0];

    if (!view) {
        return null;
    }

    // What the shown view is called beside the piece's title: her caption,
    // or which view of how many it is; nothing for a piece's only
    // photograph when it has no caption.
    const name =
        view.caption ??
        (views.length > 1 ? `view ${chosen + 1} of ${views.length}` : null);
    const titled = name ? `${title}, ${name}` : title;
    const full = view.fullSrc ?? view.src;

    // The full-size picture opens on its middle, not its top left corner,
    // which is often plain ground with nothing to say there is more: once
    // when the dialog opens (the picture's size is known from its
    // attributes), and again only if loading gave it another size. Set at
    // once, with no movement to see.
    const centreZoom = (region: HTMLDivElement | null) => {
        if (!region) {
            return;
        }

        const size = `${region.scrollWidth}x${region.scrollHeight}`;

        if (centredAt.current === size) {
            return;
        }

        centredAt.current = size;
        region.scrollLeft = (region.scrollWidth - region.clientWidth) / 2;
        region.scrollTop = (region.scrollHeight - region.clientHeight) / 2;
    };

    const choose = (index: number) => {
        setChosen(index);
        setSwitched(true);
        buttons.current[index]?.focus();
    };

    const onKeyDown = (event: KeyboardEvent, index: number) => {
        const last = views.length - 1;
        const targets: Record<string, number> = {
            ArrowRight: index === last ? 0 : index + 1,
            ArrowDown: index === last ? 0 : index + 1,
            ArrowLeft: index === 0 ? last : index - 1,
            ArrowUp: index === 0 ? last : index - 1,
            Home: 0,
            End: last,
        };
        const target = targets[event.key] as number | undefined;

        if (target !== undefined) {
            event.preventDefault();
            choose(target);
        }
    };

    return (
        <div className={cn('flex flex-col gap-4', className)}>
            <figure className="flex flex-col gap-3">
                <div className="flex min-h-48 items-center justify-center rounded-tile bg-muted p-3 sm:p-6">
                    <ArtworkImage
                        key={view.src}
                        image={{
                            ...view,
                            sizes: '(min-width: 1024px) 55vw, 100vw',
                        }}
                        loading="eager"
                        maxHeight="70svh"
                        // Another view: the picture fades in (keyed above).
                        className={
                            switched
                                ? 'animate-in ease-standard animation-duration-base fade-in-0'
                                : undefined
                        }
                    />
                </div>
                <figcaption className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                    <span className="text-small text-muted-foreground">
                        {captionLine(view, chosen, views.length)}
                    </span>
                    <a
                        ref={zoomLink}
                        href={full}
                        onClick={(event: MouseEvent) => {
                            if (
                                event.metaKey ||
                                event.ctrlKey ||
                                event.shiftKey ||
                                event.button !== 0
                            ) {
                                return;
                            }

                            event.preventDefault();
                            // Each opening starts on the middle again.
                            centredAt.current = null;
                            setZoomed(true);
                        }}
                        // Read out with what is shown, when that has a name.
                        aria-label={name ? `Zoom in: ${name}` : undefined}
                        className={cn(
                            'inline-flex min-h-11 items-center gap-2 text-small font-semibold text-link underline-offset-4 hover:underline',
                            focusRing,
                        )}
                    >
                        <Maximize2 aria-hidden="true" className="size-4" />
                        Zoom in
                    </a>
                </figcaption>
            </figure>

            {views.length > 1 && (
                <div
                    role="radiogroup"
                    aria-label={viewsLabel}
                    // On a phone four views share one line (each gives
                    // way a little); from `sm` they are as they were.
                    className="flex flex-wrap gap-2 sm:gap-3"
                >
                    {views.map((option, index) => {
                        const checked = index === chosen;

                        return (
                            <button
                                key={option.src}
                                ref={(element) => {
                                    buttons.current[index] = element;
                                }}
                                type="button"
                                role="radio"
                                // Named by its place; her caption, when
                                // it has one, is read out after it.
                                aria-label={
                                    option.caption
                                        ? `View ${index + 1}: ${option.caption}`
                                        : undefined
                                }
                                aria-checked={checked}
                                tabIndex={checked ? 0 : -1}
                                onClick={() => choose(index)}
                                onKeyDown={(event) => onKeyDown(event, index)}
                                className={cn(
                                    'flex max-w-24 min-w-0 flex-1 basis-15 cursor-pointer flex-col items-center gap-1.5 rounded-tile border p-2 text-caption sm:w-24 sm:flex-none',
                                    checked
                                        ? 'border-foreground font-semibold'
                                        : 'border-border hover:border-foreground',
                                    focusRing,
                                )}
                            >
                                <span className="flex aspect-square min-h-0 w-full max-w-18 items-center justify-center overflow-hidden bg-muted sm:size-18">
                                    <ArtworkImage
                                        fit="contain"
                                        image={{
                                            ...option,
                                            alt: '',
                                            sizes: '5rem',
                                        }}
                                    />
                                </span>
                                <span className="w-full truncate text-center">
                                    View {index + 1}
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}

            <DialogPrimitive.Root open={zoomed} onOpenChange={setZoomed}>
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-background/95 ease-standard animation-duration-base data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0" />
                    <DialogPrimitive.Content
                        aria-describedby={undefined}
                        // Back to "Zoom in" on closing, however it was opened.
                        onCloseAutoFocus={(event) => {
                            event.preventDefault();
                            zoomLink.current?.focus();
                        }}
                        className="fixed inset-0 z-50 flex flex-col bg-background text-foreground ease-enter animation-duration-base outline-none data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0"
                    >
                        <div className="flex items-center justify-between gap-4 border-b border-border px-4 py-2 sm:px-6">
                            <DialogPrimitive.Title className="min-w-0 font-heading text-h4">
                                {titled}
                            </DialogPrimitive.Title>
                            <DialogPrimitive.Close
                                className={cn(
                                    'grid size-11 shrink-0 cursor-pointer place-items-center rounded-full hover:bg-accent',
                                    focusRing,
                                )}
                            >
                                <X aria-hidden="true" className="size-5" />
                                <span className="sr-only">Close</span>
                            </DialogPrimitive.Close>
                        </div>
                        {/* Scrolls both ways; the arrow keys scroll it too. */}
                        <div
                            ref={(region) => {
                                // Called again whenever this is drawn
                                // again: centring is done once for a size.
                                zoomRegion.current = region;
                                centreZoom(region);
                            }}
                            tabIndex={0}
                            aria-label={`${titled}, full size. Scroll to see all of it.`}
                            role="region"
                            className={cn(
                                'flex flex-1 overflow-auto p-4 outline-none sm:p-6',
                                'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                            )}
                        >
                            <img
                                src={full}
                                width={view.width}
                                height={view.height}
                                alt={view.alt}
                                decoding="async"
                                onLoad={() => centreZoom(zoomRegion.current)}
                                className="m-auto block h-auto max-w-none"
                            />
                        </div>
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>
        </div>
    );
}
