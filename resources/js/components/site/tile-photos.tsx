import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type {
    DragEvent,
    KeyboardEvent,
    MouseEvent,
    PointerEvent,
    RefObject,
} from 'react';
import { ArtworkImage } from '@/components/site/artwork-image';
import { maskStyle } from '@/lib/thumbnail/mask';
import type { ThumbnailMask } from '@/lib/thumbnail/mask';
import { cn } from '@/lib/utils';
import type { ArtworkImageData, TilePhoto } from '@/types';

/*
 * A gallery tile's photographs, cycled through inside the tile.
 *
 * The first picture (the tile's own: her authored thumbnail, or the
 * piece's cover) is shown at its own proportions and gives the frame its
 * shape. The others are laid over it one at a time and cover that same
 * frame, so they may lose their edges there (D-215). With a mask (the
 * thumbnail's own, or one the list asks for) the frame is clipped to it,
 * so every photograph of the tile is seen through the same shape; the
 * dots sit beside the frame, not in it, and are never clipped. The tile's
 * size never changes, so nothing in the grid moves.
 *
 * Three parts, because the dots are buttons and must not sit inside the
 * tile's link:
 *   useTilePhotos   the tile's own state, loading and gestures
 *   TilePhotoFrame  the pictures; goes inside the link
 *   TilePhotoDots   the indicators; goes beside the link, over the frame
 * ArtworkCard puts them together.
 *
 * Nothing but the first picture is fetched until a visitor shows interest
 * in the tile: the pointer resting on it, focus reaching its dots, or a
 * drag starting. Then the next and previous are fetched, and one that is
 * chosen replaces the picture on show only once it has been decoded, so
 * the frame is never empty.
 */

/**
 * The tile's first picture; `label` names the view when she gave one, and
 * `mask` is the piece's own when the picture is her authored thumbnail.
 */
export type TileFirstPhoto = ArtworkImageData & {
    label?: string;
    mask?: ThumbnailMask | null;
    authored?: boolean;
};

/** How far a pointer travels sideways before it is a drag, in CSS pixels. */
const dragDistance = 10;
/** How long a mouse rests on a tile before its neighbours are fetched. */
const restBeforeFetching = 150;
/** The most dots in a row; with more photographs the row follows the chosen one. */
const mostDots = 5;

type Slide = {
    src: string;
    srcSet?: string;
    alt: string;
    label?: string;
};

export type TilePhotoCycle = {
    /** How many photographs there are, the first included. */
    count: number;
    /** The one chosen (its dot is current), from 0. */
    chosen: number;
    /** The one on show: the chosen one once it has arrived. */
    shown: number;
    /** The one that was on show before, kept underneath while the new one fades in. */
    under: number | null;
    first: TileFirstPhoto;
    slides: Slide[];
    /** The `sizes` an alternate was asked for with. */
    sizesOf: (index: number) => string | undefined;
    choose: (index: number) => void;
    step: (by: 1 | -1) => void;
    /** Fetch the neighbours of the chosen one: a visitor has shown interest. */
    prepare: () => void;
    settled: () => void;
    frame: RefObject<HTMLDivElement | null>;
    frameProps: {
        onPointerDown: (event: PointerEvent<HTMLDivElement>) => void;
        onPointerMove: (event: PointerEvent<HTMLDivElement>) => void;
        onPointerUp: (event: PointerEvent<HTMLDivElement>) => void;
        onPointerCancel: (event: PointerEvent<HTMLDivElement>) => void;
    };
    /** For the element that holds the link and the dots. */
    tileProps: {
        onClickCapture: (event: MouseEvent) => void;
        onDragStart: (event: DragEvent) => void;
        onPointerEnter: (event: PointerEvent) => void;
        onPointerLeave: (event: PointerEvent) => void;
    };
};

function reducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * The state of one tile's photographs. Each tile has its own; it lasts as
 * long as the tile is on the page (more pieces loading does not disturb
 * it).
 */
export function useTilePhotos(
    first: TileFirstPhoto,
    photos: TilePhoto[],
): TilePhotoCycle {
    const count = photos.length + 1;
    const [chosen, setChosen] = useState(0);
    const [show, setShow] = useState<{ shown: number; under: number | null }>({
        shown: 0,
        under: null,
    });
    const frame = useRef<HTMLDivElement>(null);
    const latest = useRef(0);
    // Alternates asked for (kept, so the browser keeps them decoded), the
    // ones that have arrived, and the `sizes` each was asked for with.
    const asked = useRef(new Map<number, HTMLImageElement>());
    const arrived = useRef(new Set<number>());
    const sizes = useRef(new Map<number, string>());
    const drag = useRef<{
        id: number;
        x: number;
        y: number;
        dragging: boolean;
    } | null>(null);
    const swallowClick = useRef(false);
    const rest = useRef(0);

    useEffect(
        () => () => {
            window.clearTimeout(rest.current);
        },
        [],
    );

    /**
     * The width an alternate has to be to cover the frame, as `sizes`: the
     * frame's own width, or more when the photograph is less upright than
     * the frame and so is fitted by its height.
     */
    const coverSizes = useCallback(
        (photo: TilePhoto): string | undefined => {
            const box = frame.current?.getBoundingClientRect();

            if (!box || box.width === 0 || box.height === 0) {
                return first.sizes;
            }

            const wider = Math.max(
                1,
                photo.width / photo.height / (box.width / box.height),
            );

            return `${Math.ceil(box.width * wider)}px`;
        },
        [first.sizes],
    );

    const fetchPhoto = useCallback(
        (index: number): Promise<void> => {
            const photo = photos[index - 1];

            if (!photo || arrived.current.has(index)) {
                return Promise.resolve();
            }

            let image = asked.current.get(index);

            if (!image) {
                const asSizes = coverSizes(photo);
                image = new Image();
                image.decoding = 'async';

                // `sizes` before `srcset` before `src`: one request, for
                // the file the tile will draw.
                if (asSizes) {
                    image.sizes = asSizes;
                    sizes.current.set(index, asSizes);
                }

                image.srcset = photo.srcSet;
                image.src = photo.src;
                asked.current.set(index, image);
            }

            return image.decode().then(
                () => {
                    arrived.current.add(index);
                },
                () => {
                    // It could not be fetched or decoded: shown anyway (the
                    // picture in the page tries again), asked afresh later.
                    asked.current.delete(index);
                },
            );
        },
        [photos, coverSizes],
    );

    const present = useCallback((index: number) => {
        setShow((current) =>
            current.shown === index
                ? current
                : {
                      shown: index,
                      under: reducedMotion() ? null : current.shown,
                  },
        );
    }, []);

    const prepareAround = useCallback(
        (index: number) => {
            void fetchPhoto((index + 1) % count);
            void fetchPhoto((index - 1 + count) % count);
        },
        [fetchPhoto, count],
    );

    const choose = useCallback(
        (index: number) => {
            const next = ((index % count) + count) % count;

            latest.current = next;
            setChosen(next);

            if (next === 0 || arrived.current.has(next)) {
                present(next);
            } else {
                // What is on show stays until the new one can be drawn.
                void fetchPhoto(next).then(() => {
                    if (latest.current === next) {
                        present(next);
                    }
                });
            }

            prepareAround(next);
        },
        [count, fetchPhoto, prepareAround, present],
    );

    const step = useCallback(
        (by: 1 | -1) => choose(latest.current + by),
        [choose],
    );

    const prepare = useCallback(
        () => prepareAround(latest.current),
        [prepareAround],
    );

    const settled = useCallback(() => {
        setShow((current) =>
            current.under === null ? current : { ...current, under: null },
        );
    }, []);

    return useMemo(() => {
        const slides: Slide[] = [first, ...photos];

        return {
            count,
            chosen,
            shown: show.shown,
            under: show.under,
            first,
            slides,
            sizesOf: (index) => sizes.current.get(index) ?? first.sizes,
            choose,
            step,
            prepare,
            settled,
            frame,
            frameProps: {
                onPointerDown: (event) => {
                    swallowClick.current = false;

                    if (
                        !event.isPrimary ||
                        (event.pointerType === 'mouse' && event.button !== 0)
                    ) {
                        return;
                    }

                    drag.current = {
                        id: event.pointerId,
                        x: event.clientX,
                        y: event.clientY,
                        dragging: false,
                    };
                },
                onPointerMove: (event) => {
                    const start = drag.current;

                    if (
                        !start ||
                        start.id !== event.pointerId ||
                        start.dragging
                    ) {
                        return;
                    }

                    const across = Math.abs(event.clientX - start.x);
                    const down = Math.abs(event.clientY - start.y);

                    if (down > dragDistance && down >= across) {
                        // Up or down: scrolling, or nothing of ours.
                        drag.current = null;
                    } else if (across > dragDistance && across > down) {
                        start.dragging = true;
                        // The release is ours wherever it happens.
                        event.currentTarget.setPointerCapture(event.pointerId);
                        prepare();
                    }
                },
                onPointerUp: (event) => {
                    const start = drag.current;
                    drag.current = null;

                    if (
                        !start ||
                        start.id !== event.pointerId ||
                        !start.dragging
                    ) {
                        return;
                    }

                    const across = event.clientX - start.x;

                    // Dragged back to where it began: no change, and still
                    // not a click.
                    if (Math.abs(across) > dragDistance) {
                        step(across < 0 ? 1 : -1);
                    }

                    // The click that follows a drag must not follow the
                    // link; a click that never comes must not cost the next
                    // one.
                    swallowClick.current = true;
                    window.setTimeout(() => {
                        swallowClick.current = false;
                    }, 0);
                },
                onPointerCancel: () => {
                    drag.current = null;
                },
            },
            tileProps: {
                onClickCapture: (event) => {
                    if (swallowClick.current) {
                        swallowClick.current = false;
                        event.preventDefault();
                        event.stopPropagation();
                    }
                },
                // Neither the link nor a picture is picked up and carried
                // off by a mouse: that would end the drag.
                onDragStart: (event) => event.preventDefault(),
                onPointerEnter: (event) => {
                    if (event.pointerType !== 'mouse') {
                        return;
                    }

                    window.clearTimeout(rest.current);
                    rest.current = window.setTimeout(
                        prepare,
                        restBeforeFetching,
                    );
                },
                onPointerLeave: () => window.clearTimeout(rest.current),
            },
        };
    }, [first, photos, count, chosen, show, choose, step, prepare, settled]);
}

const fadeIn =
    'motion-safe:animate-in motion-safe:ease-standard motion-safe:animation-duration-base motion-safe:fade-in-0';

type TilePhotoFrameProps = {
    cycle: TilePhotoCycle;
    /** The shape the frame is clipped to, already decided (resolveMask). */
    mask?: ThumbnailMask | null;
    loading?: 'lazy' | 'eager';
};

/**
 * The tile's pictures. The first is in the flow, whole, exactly as a tile
 * without other photographs draws it, and stays there to hold the frame's
 * shape; another photograph covers it. Dragging sideways across the frame
 * goes to the next or the previous one; `touch-action` leaves scrolling up
 * and down, and pinching, to the browser.
 */
export function TilePhotoFrame({
    cycle,
    mask = null,
    loading,
}: TilePhotoFrameProps) {
    const { first, shown, under, slides } = cycle;
    const top = slides[shown];
    const below = under !== null && under > 0 ? slides[under] : null;

    return (
        <div
            ref={cycle.frame}
            data-photo-frame=""
            data-photo-shown={shown + 1}
            className="relative mx-auto w-full touch-pan-y touch-pinch-zoom select-none"
            style={{ maxWidth: first.width, ...maskStyle(mask) }}
            {...cycle.frameProps}
        >
            <ArtworkImage
                image={{ ...first, alt: shown === 0 ? first.alt : '' }}
                loading={loading}
                draggable={false}
                className="w-full"
            />
            {below && under !== null && (
                <img
                    key={`under-${under}`}
                    src={below.src}
                    srcSet={below.srcSet}
                    sizes={cycle.sizesOf(under)}
                    alt=""
                    aria-hidden="true"
                    draggable={false}
                    className="absolute inset-0 size-full object-cover"
                />
            )}
            {shown > 0 ? (
                <img
                    key={shown}
                    src={top.src}
                    srcSet={top.srcSet}
                    sizes={cycle.sizesOf(shown)}
                    alt={top.alt}
                    draggable={false}
                    onAnimationEnd={cycle.settled}
                    className={cn(
                        'absolute inset-0 size-full object-cover',
                        fadeIn,
                    )}
                />
            ) : (
                below && (
                    // Back to the first: a copy of it fades in over the
                    // one being left, then goes.
                    <img
                        key="first-again"
                        src={first.src}
                        srcSet={first.srcSet}
                        sizes={first.sizes}
                        alt=""
                        aria-hidden="true"
                        draggable={false}
                        onAnimationEnd={cycle.settled}
                        className={cn('absolute inset-0 size-full', fadeIn)}
                    />
                )
            )}
        </div>
    );
}

type TilePhotoDotsProps = {
    cycle: TilePhotoCycle;
    /** The piece's name, for the group's own: "Photos of Heron". */
    title: string;
    className?: string;
};

/**
 * One dot for each photograph, the chosen one ringed (`.photo-dot` in
 * app.css). A group of buttons with one place in the tab order: Left and
 * Right go round, Home and End to the first and last. Each visible dot is
 * 6 pixels across inside a 24 pixel button. With more than five
 * photographs, five dots are shown, around the chosen one.
 */
export function TilePhotoDots({ cycle, title, className }: TilePhotoDotsProps) {
    const { count, chosen, slides } = cycle;
    const group = useRef<HTMLDivElement>(null);
    const focusChosen = useRef(false);

    useEffect(() => {
        if (focusChosen.current) {
            focusChosen.current = false;
            group.current
                ?.querySelector<HTMLButtonElement>('[aria-current="true"]')
                ?.focus();
        }
    }, [chosen]);

    const from =
        count > mostDots
            ? Math.min(
                  Math.max(chosen - Math.floor(mostDots / 2), 0),
                  count - mostDots,
              )
            : 0;
    const dots = Array.from(
        { length: Math.min(count, mostDots) },
        (_, position) => from + position,
    );

    const onKeyDown = (event: KeyboardEvent) => {
        const to = {
            ArrowRight: chosen + 1,
            ArrowLeft: chosen - 1,
            Home: 0,
            End: count - 1,
        }[event.key];

        if (
            to === undefined ||
            event.altKey ||
            event.ctrlKey ||
            event.metaKey
        ) {
            return;
        }

        event.preventDefault();
        focusChosen.current = true;
        cycle.choose(to);
    };

    return (
        <div
            ref={group}
            role="group"
            aria-label={`Photos of ${title}`}
            className={cn('photo-dots', className)}
            onKeyDown={onKeyDown}
            onFocus={(event) => {
                // Reached by keyboard: the arrows come next. A press or a
                // tap chooses for itself.
                if (event.target.matches(':focus-visible')) {
                    cycle.prepare();
                }
            }}
        >
            {dots.map((index) => {
                const label = slides[index].label;

                return (
                    <button
                        key={index}
                        type="button"
                        className="photo-dot"
                        aria-label={`Photo ${index + 1} of ${count}${label ? `, ${label}` : ''}`}
                        aria-current={index === chosen ? 'true' : undefined}
                        tabIndex={index === chosen ? 0 : -1}
                        onClick={() => cycle.choose(index)}
                    />
                );
            })}
        </div>
    );
}
