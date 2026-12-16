import { motionValue } from 'motion/react';
import type { MotionValue } from 'motion/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type {
    CSSProperties,
    DragEvent,
    KeyboardEvent,
    MouseEvent,
    PointerEvent,
    RefObject,
} from 'react';
import { flushSync } from 'react-dom';
import { ArtworkImage } from '@/components/site/artwork-image';
import { maskStyle } from '@/lib/thumbnail/mask';
import type { ThumbnailMask } from '@/lib/thumbnail/mask';
import { cn } from '@/lib/utils';
import { motionAnimate, photoReveal, readMotionTokens } from '@/motion';
import type { CubicBezier, MotionTokens } from '@/motion';
import type { ArtworkImageData, TilePhoto } from '@/types';

/*
 * An exhibition tile's photographs, cycled through inside the tile.
 *
 * The first picture (the tile's own: in the gallery her authored
 * thumbnail, or the piece's cover) is shown at its own proportions and
 * gives the frame its shape. The others are laid over it one at a time and cover that same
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
 * ExhibitionTile puts them together (exhibition-tile.tsx).
 *
 * Nothing but the first picture is fetched until a visitor shows interest
 * in the tile: the pointer resting on it, focus reaching its dots, or a
 * drag starting. Then the next and previous are fetched, and one that is
 * chosen replaces the picture on show only once it has been decoded, so
 * the frame is never empty.
 *
 * One photograph replaces another by a sweep: the one coming in is laid
 * over the one on show and seen through a soft-edged mask (`.photo-reveal`
 * in app.css) that crosses the frame, from the right for the next and from
 * the left for the previous. How far it has crossed is one number from 0
 * to 1, written to the frame as `--photo-reveal`; a drag sets it from the
 * pointer, and Motion carries it to 1 or back to 0 when the drag is let
 * go, or from 0 to 1 for a dot or a key. Its numbers are `photoReveal`
 * (motion/presets.ts, docs/motion.md). React draws only when a photograph
 * joins or leaves the frame, never for a movement of the pointer.
 */

/**
 * The tile's first picture; `caption` is her caption for it when she wrote
 * one (never her working label, which stays in the studio), and `mask` is the picture's own when it has one (in the gallery, the mask of
 * her authored thumbnail).
 */
export type TileFirstPhoto = ArtworkImageData & {
    caption?: string;
    mask?: ThumbnailMask | null;
    authored?: boolean;
};

/** How far a pointer travels sideways before it is a drag, in CSS pixels. */
const dragDistance = 10;
/** How long a mouse rests on a tile before its neighbours are fetched. */
const restBeforeFetching = 150;
/** The most dots in a row; with more photographs the row follows the chosen one. */
const mostDots = 5;
/** A pointer still for this many milliseconds before it is let go was not flicked. */
const flickWithin = 100;
/** A photograph arriving under a drag less far across than this just appears. */
const catchUpFrom = 0.1;

type Slide = {
    src: string;
    srcSet?: string;
    alt: string;
    caption?: string;
};

/** The way round: 1 to the next (it comes from the right), -1 to the previous. */
type Way = 1 | -1;

/** A photograph coming in over the one on show. */
type Reveal = { index: number; way: Way };

/** A pointer that is down on the frame, and what it has done since. */
type Drag = {
    id: number;
    x: number;
    y: number;
    dragging: boolean;
    /** The photograph chosen when the drag began. */
    from: number;
    /** The frame's width when the drag began. */
    width: number;
    /** How far across the frame the pointer is from where it began, 0 to 1. */
    amount: number;
    way: Way;
    /** Where and when the pointer last was, and its speed across then. */
    lastX: number;
    lastTime: number;
    speed: number;
    /** Photographs that could not be fetched during this drag. */
    failed: Set<number>;
    /**
     * It has been let go, or taken away: nothing more follows it. One
     * taken away while the pointer is still down stays held until the
     * pointer is lifted, so that the click then is not the link's.
     */
    ended: boolean;
};

/** Something of Motion's that is running and can be stopped. */
type Playing = { stop: () => void };

export type TilePhotoCycle = {
    /** How many photographs there are, the first included. */
    count: number;
    /** The one chosen (its dot is current), from 0. */
    chosen: number;
    /** The one on show: the chosen one once it has arrived and is in. */
    shown: number;
    /** The one coming in over it, during a drag or a sweep. */
    over: Reveal | null;
    first: TileFirstPhoto;
    slides: Slide[];
    /** The `sizes` an alternate was asked for with. */
    sizesOf: (index: number) => string | undefined;
    choose: (index: number) => void;
    step: (by: Way) => void;
    /** Fetch the neighbours of the chosen one: a visitor has shown interest. */
    prepare: () => void;
    frame: RefObject<HTMLDivElement | null>;
    frameProps: {
        onPointerDown: (event: PointerEvent<HTMLDivElement>) => void;
        onPointerMove: (event: PointerEvent<HTMLDivElement>) => void;
        onPointerUp: (event: PointerEvent<HTMLDivElement>) => void;
        onPointerCancel: (event: PointerEvent<HTMLDivElement>) => void;
        onLostPointerCapture: (event: PointerEvent<HTMLDivElement>) => void;
    };
    /** For the element that holds the link and the dots. */
    tileProps: {
        onClickCapture: (event: MouseEvent) => void;
        onDragStart: (event: DragEvent) => void;
        onPointerEnter: (event: PointerEvent) => void;
        onPointerLeave: (event: PointerEvent) => void;
    };
};

/**
 * For a tile with one photograph, the frame's rule that a drag is never a
 * click: a pointer that went down on the picture and travelled sideways
 * further than `dragDistance` (and more sideways than up or down) does not
 * follow the tile's link when it is let go, as on a tile with several. It
 * draws nothing and says nothing. Spread `link` on the link and `picture`
 * on an element round the picture.
 *
 * A click made by the keyboard always follows; so does a click whose
 * pointer never moved that far. A drag let go outside the tile ends with no
 * click here to forget it by, so it is forgotten by whatever comes next: a
 * key, or a new press anywhere on the tile. (A keyboard's click cannot be
 * told by `detail` alone: it is 0 in Chromium and WebKit and 1 in Firefox.)
 */
export function useDragIsNotAClick(): {
    link: {
        onPointerDownCapture: () => void;
        onKeyDown: () => void;
        onPointerMove: (event: PointerEvent) => void;
        onClickCapture: (event: MouseEvent) => void;
    };
    picture: { onPointerDown: (event: PointerEvent) => void };
} {
    const held = useRef<{ id: number; x: number; y: number } | null>(null);
    const dragged = useRef(false);

    return useMemo(
        () => ({
            picture: {
                onPointerDown: (event) => {
                    dragged.current = false;
                    held.current =
                        event.isPrimary &&
                        (event.pointerType !== 'mouse' || event.button === 0)
                            ? {
                                  id: event.pointerId,
                                  x: event.clientX,
                                  y: event.clientY,
                              }
                            : null;
                },
            },
            link: {
                // Before the picture hears the same press (it is inside).
                onPointerDownCapture: () => {
                    dragged.current = false;
                    held.current = null;
                },
                onKeyDown: () => {
                    dragged.current = false;
                    held.current = null;
                },
                onPointerMove: (event) => {
                    const from = held.current;

                    if (!from || from.id !== event.pointerId) {
                        return;
                    }

                    const across = Math.abs(event.clientX - from.x);
                    const down = Math.abs(event.clientY - from.y);

                    if (down > dragDistance && down >= across) {
                        // Up or down: scrolling, or nothing of ours.
                        held.current = null;
                    } else if (across > dragDistance && across > down) {
                        dragged.current = true;
                        held.current = null;
                    }
                },
                onClickCapture: (event) => {
                    const wasDragged = dragged.current;

                    dragged.current = false;
                    held.current = null;

                    if (wasDragged && event.detail !== 0) {
                        event.preventDefault();
                        event.stopPropagation();
                    }
                },
            },
        }),
        [],
    );
}

function reducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function seconds(
    duration: keyof MotionTokens['duration'] | number,
    tokens: MotionTokens,
): number {
    return typeof duration === 'number' ? duration : tokens.duration[duration];
}

function bezier(
    easing: keyof MotionTokens['ease'] | CubicBezier,
    tokens: MotionTokens,
): [number, number, number, number] {
    return [...(typeof easing === 'string' ? tokens.ease[easing] : easing)];
}

/**
 * The state of one tile's photographs. Each tile has its own; it lasts as
 * long as the tile is on the page (more pieces loading does not disturb
 * it). `startAt` is the photograph on show to begin with; the piece's page
 * may begin at another than the first, a tile never does.
 */
export function useTilePhotos(
    first: TileFirstPhoto,
    photos: TilePhoto[],
    startAt = 0,
): TilePhotoCycle {
    const count = photos.length + 1;
    const start = startAt > 0 && startAt < count ? startAt : 0;
    const [chosen, setChosen] = useState(start);
    const [view, setView] = useState<{ shown: number; over: Reveal | null }>({
        shown: start,
        over: null,
    });
    const frame = useRef<HTMLDivElement>(null);
    const latest = useRef(start);
    // What the frame holds, as `view` will say once React has drawn it.
    const shown = useRef(start);
    const over = useRef<Reveal | null>(null);
    // How far the photograph coming in has crossed the frame, 0 to 1; made
    // when a tile is first used.
    const crossed = useRef<MotionValue<number> | null>(null);
    // The sweep settling to its end, and which end: in (true) or gone.
    const settling = useRef<Playing | null>(null);
    const settlingTo = useRef(false);
    // A photograph that arrived late catching up with the pointer: the
    // part of the pointer's distance it has reached, 0 to 1.
    const catching = useRef<Playing | null>(null);
    const caught = useRef(1);
    const tokens = useRef<MotionTokens | null>(null);
    // Photographs asked for (kept, so the browser keeps them decoded), the
    // ones that have arrived (the page itself draws the one it begins
    // with), and the `sizes` each was asked for with.
    const asked = useRef(new Map<number, HTMLImageElement>());
    const arrived = useRef(new Set<number>([start]));
    const sizes = useRef(new Map<number, string>());
    const drag = useRef<Drag | null>(null);
    const whenHidden = useRef<(() => void) | null>(null);
    const swallowClick = useRef(false);
    const rest = useRef(0);

    // A tile can be given fewer photographs while it is on the page: a
    // later batch that brings the piece again brings it as it now is
    // (the gallery's pieces are matched by their slug). What was chosen,
    // on show or coming in may then be gone. Nothing below is drawn from a
    // place past the end (`within`), and the tile goes back to its first
    // photograph with nothing under way, as it was before it was touched.
    const pastTheEnd =
        chosen >= count ||
        view.shown >= count ||
        (view.over !== null && view.over.index >= count);

    useEffect(() => {
        if (!pastTheEnd) {
            return;
        }

        settling.current?.stop();
        settling.current = null;
        catching.current?.stop();
        catching.current = null;
        caught.current = 1;
        drag.current = null;
        // Numbered by place, so no longer about the same photographs.
        asked.current.clear();
        arrived.current.clear();
        arrived.current.add(0);
        sizes.current.clear();
        latest.current = 0;
        shown.current = 0;
        over.current = null;
        crossed.current?.set(0);
        setChosen(0);
        setView({ shown: 0, over: null });
    }, [pastTheEnd]);

    useEffect(
        () => () => {
            window.clearTimeout(rest.current);
            settling.current?.stop();
            catching.current?.stop();
            crossed.current?.destroy();
            crossed.current = null;

            if (whenHidden.current) {
                document.removeEventListener(
                    'visibilitychange',
                    whenHidden.current,
                );
            }
        },
        [],
    );

    /**
     * The width an alternate has to be to cover the frame, as `sizes`: the
     * frame's own width, or more when the photograph is less upright than
     * the frame and so is fitted by its height.
     */
    const coverSizes = useCallback(
        (photo: Pick<TilePhoto, 'width' | 'height'>): string | undefined => {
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
            const photo = index === 0 ? first : photos[index - 1];

            if (!photo || arrived.current.has(index)) {
                return Promise.resolve();
            }

            let image = asked.current.get(index);

            if (!image) {
                const asSizes = index === 0 ? first.sizes : coverSizes(photo);
                image = new Image();
                image.decoding = 'async';

                // `sizes` before `srcset` before `src`: one request, for
                // the file the tile will draw.
                if (asSizes) {
                    image.sizes = asSizes;
                    sizes.current.set(index, asSizes);
                }

                if (photo.srcSet) {
                    image.srcset = photo.srcSet;
                }

                image.src = photo.src;
                asked.current.set(index, image);
            }

            return image.decode().then(
                () => {
                    arrived.current.add(index);
                },
                () => {
                    // It could not be fetched or decoded: not shown, and
                    // asked afresh the next time it is wanted.
                    asked.current.delete(index);
                },
            );
        },
        [first, photos, coverSizes],
    );

    /** How far the photograph coming in has crossed, written to the frame. */
    const crossing = useCallback((): MotionValue<number> => {
        if (!crossed.current) {
            const value = motionValue(0);

            value.on('change', (amount) => {
                frame.current?.style.setProperty(
                    '--photo-reveal',
                    String(amount),
                );
            });
            crossed.current = value;
        }

        return crossed.current;
    }, []);

    /**
     * Puts a photograph on show, another coming in over it or none, and
     * has React draw it now: what is written to `--photo-reveal` next is
     * about the frame as it then is.
     */
    const lay = useCallback((on: number, coming: Reveal | null) => {
        shown.current = on;
        over.current = coming;
        flushSync(() => setView({ shown: on, over: coming }));
    }, []);

    /**
     * Ends at once whatever is under way in the frame: the photograph
     * coming in is in (`kept`), or gone.
     */
    const conclude = useCallback(
        (kept: boolean) => {
            settling.current?.stop();
            settling.current = null;
            catching.current?.stop();
            catching.current = null;
            caught.current = 1;

            const coming = over.current;

            if (coming) {
                lay(kept ? coming.index : shown.current, null);
            }

            crossed.current?.set(0);
        },
        [lay],
    );

    /** A sweep that is settling is finished; one held by a drag is dropped. */
    const finish = useCallback(() => {
        conclude(settling.current !== null && settlingTo.current);
    }, [conclude]);

    /**
     * Carries the photograph coming in the rest of the way (`kept`) or
     * back out, from wherever it is; at once where nothing may move.
     */
    const settle = useCallback(
        (kept: boolean) => {
            const value = crossing();
            const animate = reducedMotion() ? null : motionAnimate();
            const timing = (tokens.current ??= readMotionTokens());
            const left = kept ? 1 - value.get() : value.get();
            const duration =
                seconds(photoReveal.duration, timing) *
                Math.max(left, photoReveal.least);

            settling.current?.stop();
            settling.current = null;
            catching.current?.stop();
            catching.current = null;
            caught.current = 1;

            if (!animate || duration <= 0 || left <= 0) {
                conclude(kept);

                return;
            }

            let running: Playing | null = null;
            const playing: Playing = { stop: () => running?.stop() };

            settling.current = playing;
            settlingTo.current = kept;
            running = animate(value, kept ? 1 : 0, {
                duration,
                ease: bezier(photoReveal.easing, timing),
                onComplete: () => {
                    // Not one that was stopped for another to begin.
                    if (settling.current === playing) {
                        conclude(kept);
                    }
                },
            });
        },
        [conclude, crossing],
    );

    /** Sweeps a photograph that can be drawn in over the one on show. */
    const sweepTo = useCallback(
        (index: number, way: Way) => {
            finish();

            if (index === shown.current) {
                return;
            }

            if (reducedMotion() || !motionAnimate()) {
                lay(index, null);

                return;
            }

            lay(shown.current, { index, way });
            settle(true);
        },
        [finish, lay, settle],
    );

    const prepareAround = useCallback(
        (index: number) => {
            void fetchPhoto((index + 1) % count);
            void fetchPhoto((index - 1 + count) % count);
        },
        [fetchPhoto, count],
    );

    /**
     * Chooses a photograph: its dot is current at once, and it is swept in
     * when it can be drawn. `way` is the side it comes from (a step, a
     * drag: round the ends too); left out, a later photograph comes from
     * the right and an earlier one from the left, as the dots lie.
     */
    const chooseFrom = useCallback(
        (index: number, way?: Way) => {
            const next = ((index % count) + count) % count;
            const from = latest.current;
            const side: Way = way ?? (next > from ? 1 : -1);

            latest.current = next;
            setChosen(next);

            if (arrived.current.has(next)) {
                sweepTo(next, side);
            } else {
                // What is on show stays until the new one can be drawn.
                void fetchPhoto(next).then(() => {
                    if (latest.current !== next) {
                        return;
                    }

                    if (arrived.current.has(next)) {
                        sweepTo(next, side);
                    } else {
                        // It cannot be drawn: nothing broken is swept in.
                        // The one on show stays and is the chosen one
                        // again; choosing it later asks for it afresh.
                        latest.current = shown.current;
                        setChosen(shown.current);
                    }
                });
            }

            prepareAround(next);
        },
        [count, fetchPhoto, prepareAround, sweepTo],
    );

    const choose = useCallback(
        (index: number) => chooseFrom(index),
        [chooseFrom],
    );

    const step = useCallback(
        (by: Way) => chooseFrom(latest.current + by, by),
        [chooseFrom],
    );

    const prepare = useCallback(
        () => prepareAround(latest.current),
        [prepareAround],
    );

    /**
     * Shows a drag as it now is: the neighbour on the side the pointer
     * has gone to, crossed as far as the pointer has. Going back through
     * where the drag began changes the neighbour. One that has not arrived
     * is fetched and joins the drag when it has; until then the photograph
     * on show stays as it is.
     */
    const follow = useCallback(
        (held: Drag) => {
            if (reducedMotion()) {
                // Nothing sweeps: letting go decides.
                return;
            }

            if (settling.current) {
                finish();
            }

            const index = (((held.from + held.way) % count) + count) % count;
            let coming = over.current;

            if (!coming || coming.index !== index || coming.way !== held.way) {
                if (coming) {
                    conclude(false);
                }

                if (index === shown.current || held.failed.has(index)) {
                    return;
                }

                if (!arrived.current.has(index)) {
                    void fetchPhoto(index).then(() => {
                        if (!arrived.current.has(index)) {
                            held.failed.add(index);
                        } else if (drag.current === held && !held.ended) {
                            follow(held);
                        }
                    });

                    return;
                }

                coming = { index, way: held.way };
                crossing().set(0);
                lay(shown.current, coming);

                const animate = motionAnimate();
                const timing = (tokens.current ??= readMotionTokens());
                const duration = seconds(photoReveal.catchUp, timing);

                if (animate && duration > 0 && held.amount > catchUpFrom) {
                    // It arrived after the pointer had gone some way: it
                    // comes up to the pointer, not all at once.
                    caught.current = 0;
                    catching.current = animate(0, 1, {
                        duration,
                        ease: bezier('standard', timing),
                        onUpdate: (part) => {
                            caught.current = part;

                            if (drag.current === held && !held.ended) {
                                crossing().set(held.amount * part);
                            }
                        },
                        onComplete: () => {
                            caught.current = 1;
                        },
                    });
                }
            }

            crossing().set(held.amount * caught.current);
        },
        [conclude, count, crossing, fetchPhoto, finish, lay],
    );

    /**
     * A drag is over: let go (`kept` to be decided), or taken away (the
     * browser cancelled it, the capture was lost, the page was hidden).
     */
    const letGo = useCallback(
        (held: Drag, taken: boolean) => {
            held.ended = true;

            if (whenHidden.current) {
                document.removeEventListener(
                    'visibilitychange',
                    whenHidden.current,
                );
                whenHidden.current = null;
            }

            // Flicked: fast across, and the pointer was moving when it left.
            const flicked =
                Math.abs(held.speed) >= photoReveal.flick
                    ? held.speed < 0
                        ? 1
                        : -1
                    : 0;
            const kept =
                !taken &&
                held.amount * held.width > dragDistance &&
                flicked !== -held.way &&
                (held.amount >= photoReveal.threshold || flicked === held.way);
            const index = (((held.from + held.way) % count) + count) % count;
            const coming = over.current;

            if (!kept) {
                if (coming && !settling.current) {
                    settle(false);
                }

                return;
            }

            if (
                coming &&
                !settling.current &&
                coming.index === index &&
                coming.way === held.way
            ) {
                // Its dot now; the sweep goes on from where the pointer
                // left it.
                latest.current = index;
                setChosen(index);
                prepareAround(index);
                settle(true);
            } else {
                // Nothing is coming in (it has not arrived, or nothing may
                // move): as a dot would choose it.
                chooseFrom(index, held.way);
            }
        },
        [chooseFrom, count, prepareAround, settle],
    );

    return useMemo(() => {
        const slides: Slide[] = [first, ...photos];
        // See `pastTheEnd` above.
        const within = (index: number) => (index < slides.length ? index : 0);

        return {
            count,
            chosen: within(chosen),
            shown: within(view.shown),
            over:
                view.over && view.over.index < slides.length ? view.over : null,
            first,
            slides,
            sizesOf: (index) => sizes.current.get(index) ?? first.sizes,
            choose,
            step,
            prepare,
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
                        from: latest.current,
                        width: 1,
                        amount: 0,
                        way: 1,
                        lastX: event.clientX,
                        lastTime: event.timeStamp,
                        speed: 0,
                        failed: new Set(),
                        ended: false,
                    };
                },
                onPointerMove: (event) => {
                    const held = drag.current;

                    if (!held || held.id !== event.pointerId || held.ended) {
                        return;
                    }

                    const across = event.clientX - held.x;

                    if (!held.dragging) {
                        const down = Math.abs(event.clientY - held.y);

                        if (down > dragDistance && down >= Math.abs(across)) {
                            // Up or down: scrolling, or nothing of ours.
                            drag.current = null;

                            return;
                        }

                        if (
                            Math.abs(across) <= dragDistance ||
                            Math.abs(across) <= down
                        ) {
                            return;
                        }

                        held.dragging = true;
                        held.from = latest.current;
                        held.width = Math.max(
                            event.currentTarget.getBoundingClientRect().width,
                            1,
                        );
                        // The release is ours wherever it happens.
                        event.currentTarget.setPointerCapture(event.pointerId);
                        // A page that is hidden hears no more of the pointer.
                        whenHidden.current = () => {
                            if (
                                document.hidden &&
                                drag.current === held &&
                                !held.ended
                            ) {
                                letGo(held, true);
                            }
                        };
                        document.addEventListener(
                            'visibilitychange',
                            whenHidden.current,
                        );
                        prepare();
                    }

                    const elapsed = event.timeStamp - held.lastTime;

                    if (elapsed > 0) {
                        // Mostly the newest movement, a little of the ones
                        // before, so that one uneven event does not decide.
                        held.speed =
                            0.7 * ((event.clientX - held.lastX) / elapsed) +
                            0.3 * held.speed;
                        held.lastX = event.clientX;
                        held.lastTime = event.timeStamp;
                    }

                    if (across !== 0) {
                        held.way = across < 0 ? 1 : -1;
                    }

                    held.amount = Math.min(Math.abs(across) / held.width, 1);
                    follow(held);
                },
                onPointerUp: (event) => {
                    const held = drag.current;

                    if (!held || held.id !== event.pointerId) {
                        return;
                    }

                    drag.current = null;

                    if (!held.dragging) {
                        return;
                    }

                    if (!held.ended) {
                        if (event.timeStamp - held.lastTime > flickWithin) {
                            held.speed = 0;
                        }

                        letGo(held, false);
                    }

                    // The click that follows a drag must not follow the
                    // link, whether the drag changed the photograph or was
                    // taken back; a click that never comes must not cost
                    // the next one.
                    swallowClick.current = true;
                    window.setTimeout(() => {
                        swallowClick.current = false;
                    }, 0);
                },
                onPointerCancel: (event) => {
                    const held = drag.current;

                    if (!held || held.id !== event.pointerId) {
                        return;
                    }

                    drag.current = null;

                    if (held.dragging && !held.ended) {
                        letGo(held, true);
                    }
                },
                onLostPointerCapture: (event) => {
                    const held = drag.current;

                    // The frame's own capture only: a finger is first held
                    // by the picture it touched, which loses it to the
                    // frame when the drag is recognised. After a release
                    // this finds nothing held. Otherwise the pointer was
                    // taken from the frame mid-drag.
                    if (
                        event.target === event.currentTarget &&
                        held &&
                        held.id === event.pointerId &&
                        held.dragging &&
                        !held.ended
                    ) {
                        letGo(held, true);
                    }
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
    }, [
        first,
        photos,
        count,
        chosen,
        view,
        choose,
        step,
        prepare,
        follow,
        letGo,
    ]);
}

/** The feathered edge's width, for `.photo-reveal` (app.css). */
export const revealStyle = {
    '--photo-reveal-soft': `${photoReveal.softness * 100}%`,
} as CSSProperties;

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
 * draws the next or the previous one in over the one on show, as far as
 * the pointer has gone; `touch-action` leaves scrolling up and down, and
 * pinching, to the browser.
 *
 * At rest the frame holds the first picture and, when another is on show,
 * that one. During a drag or a sweep it holds one more, the photograph
 * coming in (`.photo-reveal`), which becomes the one on show when it is
 * in: the same element, so nothing is drawn twice. No picture here is
 * picked up by the browser's own drag.
 */
export function TilePhotoFrame({
    cycle,
    mask = null,
    loading,
}: TilePhotoFrameProps) {
    const { first, shown, over, slides } = cycle;
    const side = over ? (over.way > 0 ? 'next' : 'previous') : undefined;

    return (
        <div
            ref={cycle.frame}
            data-photo-frame=""
            data-photo-shown={shown + 1}
            data-photo-coming={over ? over.index + 1 : undefined}
            className="relative mx-auto w-full touch-pan-y touch-pinch-zoom select-none"
            style={{
                maxWidth: first.width,
                ...revealStyle,
                ...maskStyle(mask),
            }}
            {...cycle.frameProps}
        >
            <ArtworkImage
                image={{ ...first, alt: shown === 0 ? first.alt : '' }}
                loading={loading}
                draggable={false}
                className="w-full"
            />
            {shown > 0 && (
                <img
                    key={`photo-${shown}`}
                    src={slides[shown].src}
                    srcSet={slides[shown].srcSet}
                    sizes={cycle.sizesOf(shown)}
                    alt={slides[shown].alt}
                    draggable={false}
                    className="absolute inset-0 size-full object-cover"
                />
            )}
            {over &&
                (over.index > 0 ? (
                    // Says nothing until it is the one on show.
                    <img
                        key={`photo-${over.index}`}
                        src={slides[over.index].src}
                        srcSet={slides[over.index].srcSet}
                        sizes={cycle.sizesOf(over.index)}
                        alt=""
                        aria-hidden="true"
                        draggable={false}
                        data-photo-reveal={side}
                        className="photo-reveal absolute inset-0 size-full object-cover"
                    />
                ) : (
                    // Back to the first: a copy of it, whole as it is
                    // underneath, comes in over the one being left, then
                    // goes.
                    <img
                        key="first-again"
                        src={first.src}
                        srcSet={first.srcSet}
                        sizes={first.sizes}
                        alt=""
                        aria-hidden="true"
                        draggable={false}
                        data-photo-reveal={side}
                        className="photo-reveal absolute inset-0 size-full"
                    />
                ))}
        </div>
    );
}

type TilePhotoDotsProps = {
    cycle: TilePhotoCycle;
    /** What the tile shows, for the group's name: "Photos of Heron". */
    title: string;
    className?: string;
};

/**
 * One dot for each photograph, the chosen one ringed (`.photo-dot` in
 * app.css). A group of buttons with one place in the tab order: Left and
 * Right go round, Home and End to the first and last. Each visible dot is
 * 7 pixels across inside a 24 pixel button. With more than five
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
        // The arrows step, round the ends too; Home and End choose.
        const go = {
            ArrowRight: () => cycle.step(1),
            ArrowLeft: () => cycle.step(-1),
            Home: () => cycle.choose(0),
            End: () => cycle.choose(count - 1),
        }[event.key];

        if (
            go === undefined ||
            event.altKey ||
            event.ctrlKey ||
            event.metaKey
        ) {
            return;
        }

        event.preventDefault();
        focusChosen.current = true;
        go();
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
                const caption = slides[index].caption;

                return (
                    <button
                        key={index}
                        type="button"
                        className="photo-dot"
                        aria-label={`Photo ${index + 1} of ${count}${caption ? `, ${caption}` : ''}`}
                        aria-current={index === chosen ? 'true' : undefined}
                        tabIndex={index === chosen ? 0 : -1}
                        onClick={() => cycle.choose(index)}
                    />
                );
            })}
        </div>
    );
}
