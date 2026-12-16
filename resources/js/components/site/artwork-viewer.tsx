import * as DialogPrimitive from '@radix-ui/react-dialog';
import { Maximize2, X } from 'lucide-react';
import { useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent, MouseEvent, TouchEvent } from 'react';
import { revealStyle, useTilePhotos } from '@/components/exhibition';
import { ArtworkImage } from '@/components/site/artwork-image';
import { focusRing } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { PublicImage } from '@/types';

type ArtworkViewerProps = {
    /** The piece's views in order. */
    views: PublicImage[];
    /** The place of the view shown first, from 0. */
    startAt?: number;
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

/** The room the large picture is given, as `sizes`. */
const mainSizes = '(min-width: 1024px) 55vw, 100vw';
/** No taller than this, so the whole picture is in the window. */
const mainMaxHeight = '70svh';
/**
 * The frame's height while one photograph comes in over another of a
 * different shape: from the height it has (`--viewer-from`) to the height
 * the one coming in gives it (`--viewer-to`), as far as that one has
 * crossed (`--photo-reveal`, written by useTilePhotos). So the frame is
 * already the right height when the photograph is in, and nothing jumps.
 */
const morphingHeight =
    'calc(var(--viewer-from) + (var(--viewer-to) - var(--viewer-from)) * var(--photo-reveal, 0))';
/** How far a finger travels across the full-size picture before it is a swipe, in CSS pixels. */
const zoomSwipeDistance = 60;
/** How far a press may travel in the full-size picture and still be a press, in CSS pixels. */
const zoomPressSlack = 10;
/** How far Shift with an arrow key moves the full-size picture, in CSS pixels. */
const zoomKeyScroll = 120;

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
 * Home and End choose another. Dragging or swiping sideways across the
 * picture brings the next or the previous view in, as on a gallery tile
 * (D-300): the same sweep, by the same numbers, from the same code
 * (useTilePhotos). Unlike a tile, every view is shown whole here, so the
 * frame takes the shape of each in turn.
 *
 * "Zoom in" is a link to the largest file, so it works without scripts;
 * with them it opens the picture in a dialog at its full size, to be
 * scrolled around. A click on the picture itself does the same. In the
 * dialog a click or a tap anywhere but on a control closes it, the picture
 * included, and so does Escape. There the Left and Right arrow keys go to the
 * previous and the next view (with Shift they move the picture sideways
 * instead), and so does a swipe that begins with the picture already at
 * that edge.
 */
export function ArtworkViewer(props: ArtworkViewerProps) {
    // The hooks below need a first picture.
    return props.views.length > 0 ? <Viewer {...props} /> : null;
}

function Viewer({
    views,
    startAt = 0,
    title,
    viewsLabel = 'Views of this piece',
    arriving = false,
    className,
}: ArtworkViewerProps) {
    const first = useMemo(() => ({ ...views[0], sizes: mainSizes }), [views]);
    const others = useMemo(() => views.slice(1), [views]);
    const cycle = useTilePhotos(first, others, startAt);
    const { chosen, shown, over, count } = cycle;
    const [zoomed, setZoomed] = useState(false);
    const buttons = useRef<(HTMLButtonElement | null)[]>([]);
    const zoomLink = useRef<HTMLAnchorElement>(null);
    const zoomRegion = useRef<HTMLDivElement | null>(null);
    const coming = useRef<HTMLDivElement | null>(null);
    // The size the full picture had when the dialog was put on its middle
    // (forgotten each time it is opened, and for each view), so that it is
    // done once for each size and never again after she has scrolled.
    const centredAt = useRef<string | null>(null);
    // A finger down on the full-size picture: where, and where the
    // picture was scrolled to then.
    const touch = useRef<{ x: number; y: number; left: number } | null>(null);
    // Where the press that may close the dialog began.
    const pressed = useRef<{ x: number; y: number } | null>(null);
    const view = views[chosen] ?? views[0];
    const side = over ? (over.way > 0 ? 'next' : 'previous') : undefined;

    // A photograph has begun to come in: note the height the frame has
    // and the height it will have. Before the browser draws, and before
    // the hook writes how far the photograph has crossed.
    useLayoutEffect(() => {
        const frame = cycle.frame.current;

        if (!frame) {
            return;
        }

        frame.style.removeProperty('--viewer-from');
        frame.style.removeProperty('--viewer-to');

        const layer = coming.current;
        const picture = layer?.querySelector('img');

        if (!over || !layer || !picture) {
            return;
        }

        const from = frame.getBoundingClientRect().height;
        const style = getComputedStyle(layer);
        const least = parseFloat(getComputedStyle(frame).minHeight) || 0;
        const to = Math.max(
            least,
            picture.getBoundingClientRect().height +
                parseFloat(style.paddingTop) +
                parseFloat(style.paddingBottom),
        );

        frame.style.setProperty('--viewer-from', `${from}px`);
        frame.style.setProperty('--viewer-to', `${to}px`);
    }, [cycle.frame, over]);

    // What the chosen view is called beside the piece's title: her
    // caption, or which view of how many it is; nothing for a piece's
    // only photograph when it has no caption.
    const name =
        view.caption ?? (count > 1 ? `view ${chosen + 1} of ${count}` : null);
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

    const openZoom = () => {
        // Each opening starts on the middle again.
        centredAt.current = null;
        setZoomed(true);
    };

    /**
     * A press anywhere in the dialog, the picture included, puts it away.
     * Not one on a control, which has its own meaning; nor the end of a
     * swipe or of a selection; nor one on the region's scroll bar; nor the
     * second half of the double click that opened it.
     */
    const onZoomClick = (event: MouseEvent<HTMLElement>) => {
        const from = pressed.current;
        const at = event.target as Element;
        const region = zoomRegion.current;

        pressed.current = null;

        if (
            event.defaultPrevented ||
            event.button !== 0 ||
            event.detail > 1 ||
            !from ||
            Math.hypot(event.clientX - from.x, event.clientY - from.y) >
                zoomPressSlack ||
            at.closest('a, button')
        ) {
            return;
        }

        if (region && at === region) {
            const box = region.getBoundingClientRect();

            if (
                event.clientX - box.left > region.clientWidth ||
                event.clientY - box.top > region.clientHeight
            ) {
                return;
            }
        }

        setZoomed(false);
    };

    const choose = (index: number) => {
        cycle.choose(index);
        buttons.current[index]?.focus();
    };

    /** Another view while the full-size picture is open. */
    const stepZoomed = (by: 1 | -1) => {
        centredAt.current = null;
        cycle.step(by);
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

    // In the dialog, wherever the focus is: Left and Right are the
    // previous and the next view. The full-size picture is still moved
    // sideways by the keyboard, with Shift held; up and down are the
    // browser's own, as before. With one view the arrows are left alone.
    const onZoomKeyDown = (event: KeyboardEvent) => {
        if (
            count < 2 ||
            (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') ||
            event.altKey ||
            event.ctrlKey ||
            event.metaKey
        ) {
            return;
        }

        const by = event.key === 'ArrowRight' ? 1 : -1;

        event.preventDefault();

        if (event.shiftKey) {
            zoomRegion.current?.scrollBy({ left: by * zoomKeyScroll });
        } else {
            stepZoomed(by);
        }
    };

    // A finger pans the full-size picture; that is the browser's. A swipe
    // sideways that began with the picture already at that edge (or with
    // nothing to pan) had nowhere to take it, and is the next or the
    // previous view.
    const onZoomTouchStart = (event: TouchEvent<HTMLDivElement>) => {
        const finger = event.touches[0];

        touch.current =
            count > 1 && event.touches.length === 1 && finger
                ? {
                      x: finger.clientX,
                      y: finger.clientY,
                      left: event.currentTarget.scrollLeft,
                  }
                : null;
    };

    const onZoomTouchEnd = (event: TouchEvent<HTMLDivElement>) => {
        const began = touch.current;
        const finger = event.changedTouches[0];
        const region = event.currentTarget;

        touch.current = null;

        if (!began || !finger || event.touches.length > 0) {
            return;
        }

        const across = finger.clientX - began.x;
        const down = finger.clientY - began.y;
        const furthest = region.scrollWidth - region.clientWidth;

        if (
            Math.abs(across) < zoomSwipeDistance ||
            Math.abs(across) < Math.abs(down) * 2 ||
            Math.abs(region.scrollLeft - began.left) > 1
        ) {
            return;
        }

        if (across < 0 && began.left >= furthest - 1) {
            stepZoomed(1);
        } else if (across > 0 && began.left <= 1) {
            stepZoomed(-1);
        }
    };

    /** One view, whole, in the frame's padding: on show, or coming in. */
    const picture = (index: number, said: boolean) => (
        <ArtworkImage
            image={{
                ...views[index],
                // Says nothing until it is the one on show.
                alt: said ? views[index].alt : '',
                sizes: index === 0 ? mainSizes : cycle.sizesOf(index),
            }}
            loading="eager"
            maxHeight={mainMaxHeight}
            draggable={false}
            // The first picture of a viewer put in place of another.
            className={cn(
                'shrink-0',
                arriving &&
                    index === 0 &&
                    said &&
                    'animate-in ease-standard animation-duration-base fade-in-0',
            )}
        />
    );

    return (
        <div className={cn('flex flex-col gap-4', className)}>
            <figure
                className="flex flex-col gap-3"
                // A drag across the picture is never a click on it, and
                // the picture is not carried off by the mouse.
                onClickCapture={cycle.tileProps.onClickCapture}
                onDragStart={cycle.tileProps.onDragStart}
            >
                {/*
                 * The frame. At rest it holds the view on show, in the
                 * flow, and has its height. While another comes in, that
                 * one lies over the whole frame on the frame's own ground
                 * and is seen through the sweep's mask (`.photo-reveal`),
                 * and the frame's height goes with it. The one that came
                 * in is then the one on show: the same element (the same
                 * key), so it is not drawn twice.
                 */}
                <div
                    ref={cycle.frame}
                    data-viewer-frame=""
                    data-photo-shown={shown + 1}
                    data-photo-coming={over ? over.index + 1 : undefined}
                    className={cn(
                        'relative flex min-h-48 cursor-zoom-in touch-pan-y touch-pinch-zoom flex-col justify-center rounded-tile bg-muted select-none',
                        over && 'overflow-hidden',
                    )}
                    style={{
                        ...revealStyle,
                        height: over ? morphingHeight : undefined,
                    }}
                    {...cycle.frameProps}
                    onPointerEnter={cycle.tileProps.onPointerEnter}
                    onPointerLeave={cycle.tileProps.onPointerLeave}
                    // The picture is pressed to see it larger, as "Zoom
                    // in" is; that link is the control with a name, for
                    // the keyboard and for a screen reader.
                    onClick={(event: MouseEvent) => {
                        if (!event.defaultPrevented && event.button === 0) {
                            openZoom();
                        }
                    }}
                >
                    <div
                        key={`view-${shown}`}
                        data-photo-view={shown + 1}
                        className="flex shrink-0 items-center justify-center p-3 sm:p-6"
                    >
                        {picture(shown, true)}
                    </div>
                    {over && (
                        <div
                            key={`view-${over.index}`}
                            ref={coming}
                            aria-hidden="true"
                            data-photo-view={over.index + 1}
                            data-photo-reveal={side}
                            className="photo-reveal absolute inset-0 flex items-center justify-center overflow-hidden rounded-tile bg-muted p-3 sm:p-6"
                        >
                            {picture(over.index, false)}
                        </div>
                    )}
                </div>
                <figcaption className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                    <span className="text-small text-muted-foreground">
                        {captionLine(view, chosen, count)}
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
                            openZoom();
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

            {count > 1 && (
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
                        onKeyDown={onZoomKeyDown}
                        onPointerDown={(event) => {
                            pressed.current = event.isPrimary
                                ? { x: event.clientX, y: event.clientY }
                                : null;
                        }}
                        onPointerCancel={() => {
                            pressed.current = null;
                        }}
                        onClick={onZoomClick}
                        className="fixed inset-0 z-50 flex flex-col bg-background text-foreground ease-enter animation-duration-base outline-none data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0"
                    >
                        <div className="flex items-center justify-between gap-4 border-b border-border px-4 py-2 sm:px-6">
                            <DialogPrimitive.Title
                                // Read out when the arrows change the view.
                                aria-live="polite"
                                className="min-w-0 font-heading text-h4"
                            >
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
                        {/* Scrolls both ways; up and down by the arrow keys too. */}
                        <div
                            ref={(region) => {
                                // Called again whenever this is drawn
                                // again: centring is done once for a size.
                                zoomRegion.current = region;
                                centreZoom(region);
                            }}
                            tabIndex={0}
                            aria-label={
                                count > 1
                                    ? `${titled}, full size. Scroll to see all of it. The left and right arrow keys show the other views.`
                                    : `${titled}, full size. Scroll to see all of it.`
                            }
                            role="region"
                            onTouchStart={onZoomTouchStart}
                            onTouchEnd={onZoomTouchEnd}
                            onTouchCancel={() => {
                                touch.current = null;
                            }}
                            className={cn(
                                'flex flex-1 cursor-zoom-out overflow-auto p-4 outline-none select-none sm:p-6',
                                'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                            )}
                        >
                            <img
                                // Another view is another picture: not the
                                // one before it, stretched to a new shape
                                // while the file arrives.
                                key={full}
                                src={full}
                                width={view.width}
                                height={view.height}
                                alt={view.alt}
                                decoding="async"
                                // Never picked up and carried off as a file.
                                draggable={false}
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
