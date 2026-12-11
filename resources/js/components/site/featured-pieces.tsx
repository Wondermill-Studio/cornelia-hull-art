import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react';
import type { CSSProperties, KeyboardEvent } from 'react';
import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import type { ThumbnailData } from '@/components/site/artwork-thumbnail';
import { CommerceFlags } from '@/components/site/commerce-flags';
import { Eyebrow } from '@/components/site/eyebrow';
import { Panel } from '@/components/site/panel';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import { motionAnimate, readMotionTokens } from '@/motion';
import type { ArtworkImageData, OriginalFlag, PrintFlag } from '@/types';

/**
 * A featured piece as the section needs it. The home page's `FeaturedPiece`
 * (App\Http\Controllers\Site\HomeController) is one.
 */
export type FeaturedPieceData = {
    slug: string;
    href: string;
    title: string;
    summary?: string;
    original?: OriginalFlag;
    print?: PrintFlag;
    /**
     * The small picture the piece is chosen by: her authored thumbnail
     * when she made one, else the cover photograph.
     */
    image: ThumbnailData;
    /** The picture shown large: the cover photograph, whole. */
    picture: ArtworkImageData;
};

type FeaturedPiecesProps = {
    /** In the order they are offered. With none, nothing is rendered. */
    pieces: FeaturedPieceData[];
    /** The section's name, in small capitals above everything else. */
    eyebrow?: string;
    /** The id of that name, which labels the section. */
    id?: string;
    className?: string;
};

/**
 * The tallest the picture is drawn: the lengths of a CSS `min()`.
 * `stageRem` is the fixed one, for the `sizes` of the picture.
 */
const stageRem = 34;
const stageMaxHeight = `${stageRem}rem, 72svh`;

/**
 * What the browser is told about the picture's width, so it fetches a
 * file of the right size: the column's width, and no wider than the
 * tallest stage makes a picture of these proportions.
 */
function pictureSizes(picture: ArtworkImageData): string {
    const widest = `${((stageRem * picture.width) / picture.height).toFixed(1)}rem`;

    return `(min-width: 1024px) min(52vw, 51rem, ${widest}), min(90vw, ${widest})`;
}

function reducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** The desktop arrangement (`lg`), where the section keeps one size. */
function wide(): boolean {
    return window.matchMedia('(min-width: 64rem)').matches;
}

const timing = 'ease-standard animation-duration-base';

/**
 * How a change of piece goes. `swap`: the pictures cross-fade and the
 * words rise in, the section keeping its size (the desktop arrangement,
 * reduced motion, or a piece as tall as the last). Narrower, the section
 * is as tall as the piece on show needs: `measure` is the moment between
 * the new piece being put in the page and the first frame, when its
 * height is read; then `grow` or `shrink` (FeaturedPieces, "A change of
 * piece").
 */
type Phase = 'swap' | 'measure' | 'grow' | 'shrink';

/** Delays, in milliseconds, of a change's parts after its first frame. */
type Delays = { picture: number; words: number };

const noDelays: Delays = { picture: 0, words: 0 };

/**
 * The home page's featured pieces, one at a time, chosen by the visitor
 * (never by a timer): the section's name, the picker, the chosen piece's
 * cover photograph, whole, and its title, description, what can be bought
 * of it and the way to its page.
 *
 * - **The picker** is there with two pieces or more: a group named
 *   "Featured pieces" of small pictures, one button each ("Title, 2 of
 *   4"), the chosen one `aria-current="true"`, at full strength and
 *   underlined. It is one stop for the keyboard: Left and Right go round,
 *   Home and End to the ends, and the focus follows. What is then shown is
 *   said politely to a screen reader. It never moves when another piece
 *   is chosen.
 * - **From `lg`** the words begin level with the top of the stage and the
 *   picker ends level with its foot, in a column of five twelfths beside
 *   the picture's seven. The stage is as tall as the tallest of the pieces
 *   needs (never more than 34rem or 72% of the screen's height) and every
 *   piece's words stand in the same place, so the section keeps one size
 *   whichever piece is shown. With one piece there is no picker, and the
 *   words are centred beside the picture.
 * - **Narrower** (the owner's AU-42, `D-259`) the section's name, the
 *   picker, the picture and then the shown piece's words follow one
 *   another, so that the picker and the picture are seen together. The
 *   stage takes the shown piece's own proportions, never flatter than 4:3
 *   nor taller than the desktop stage, and only the shown piece's words
 *   take room: the section is as tall as that piece needs.
 * - **The order in the page is the order seen** at either width. The words
 *   come before the picker on a desktop and after the picture on a phone,
 *   so they are written twice, one copy for each (`max-lg:hidden`,
 *   `lg:hidden`); the other copy is not displayed, so it is neither read
 *   nor reached.
 * - **Pictures.** Only the first piece's is in the page at first. The
 *   next is fetched when the browser is idle, and any other when its
 *   button is pointed at or focused. A chosen piece replaces the one on
 *   show once its picture has been decoded.
 * - **A change of piece.** The picture fades in as the one before fades
 *   out, and the words fade in rising a little (`base`). Narrower, where
 *   the section changes height, the change is put in order so that no
 *   picture is ever cut by a moving edge and nothing jumps: for a taller
 *   piece, the old words go and the section eases to its new height
 *   (`slow`), the pictures cross-fading meanwhile if the new one already
 *   fits, else once it has grown, and then the words rise; for a shorter
 *   one, the pictures cross-fade first and then the section eases up as
 *   the words rise. What follows the
 *   section moves with its edge. Choosing again in the middle starts from
 *   where things are. Nothing moves under reduced motion: the piece is
 *   replaced and the section takes its height at once (docs/motion.md).
 */
export function FeaturedPieces({
    pieces,
    eyebrow = 'Featured',
    id = 'featured-title',
    className,
}: FeaturedPiecesProps) {
    const count = pieces.length;
    /** The piece the picker marks: at once. */
    const [chosen, setChosen] = useState(0);
    /**
     * The piece on show, the one it is replacing, whether any was chosen
     * yet, and how the change goes.
     */
    const [show, setShow] = useState<{
        shown: number;
        leaving: number | null;
        changed: boolean;
        phase: Phase;
        delays: Delays;
    }>({
        shown: 0,
        leaving: null,
        changed: false,
        phase: 'swap',
        delays: noDelays,
    });
    const wanted = useRef(0);
    const asked = useRef(new Map<string, HTMLImageElement>());
    const arrived = useRef(new Set<string>());
    const buttons = useRef<(HTMLButtonElement | null)[]>([]);
    /** The picture and the words below it, on a narrow screen. */
    const view = useRef<HTMLDivElement>(null);
    /** The view's height when the change began. */
    const startHeight = useRef(0);
    /** The view's change of height under way. */
    const resizing = useRef<{ stop: () => void } | null>(null);
    /** When the piece coming in begins to show (`performance.now()`). */
    const showsAt = useRef(0);

    const fetchPicture = useCallback(
        ({ picture }: FeaturedPieceData): Promise<void> => {
            if (arrived.current.has(picture.src)) {
                return Promise.resolve();
            }

            let image = asked.current.get(picture.src);

            if (!image) {
                image = new Image();
                image.decoding = 'async';
                // `sizes` before `srcset` before `src`: one request, for
                // the file the stage will draw.
                image.sizes = pictureSizes(picture);

                if (picture.srcSet) {
                    image.srcset = picture.srcSet;
                }

                image.src = picture.src;
                asked.current.set(picture.src, image);
            }

            return image.decode().then(
                () => {
                    arrived.current.add(picture.src);
                },
                () => {
                    // It could not be fetched or decoded: shown anyway (the
                    // picture in the page tries again), asked afresh later.
                    asked.current.delete(picture.src);
                },
            );
        },
        [],
    );

    const choose = useCallback(
        (index: number) => {
            const to = (index + count) % count;
            const piece = pieces[to];

            if (!piece) {
                return;
            }

            wanted.current = to;
            setChosen(to);
            void fetchPicture(piece).then(() => {
                // Unless another was chosen while this one was on its way.
                if (wanted.current !== to) {
                    return;
                }

                const still = reducedMotion();
                const element = view.current;
                // Only narrower, where the section follows the piece, and
                // only once the animation code is here.
                const gradual =
                    !still &&
                    element !== null &&
                    !wide() &&
                    motionAnimate() !== null;

                if (gradual) {
                    // Where it is now, part of the way through a change
                    // if one is under way.
                    startHeight.current =
                        element.getBoundingClientRect().height;
                }

                setShow((current) => {
                    if (current.shown === to) {
                        return current;
                    }

                    // The picture seen now: the one before, while the one
                    // coming in has not begun to show.
                    const seen =
                        current.leaving !== null &&
                        performance.now() < showsAt.current
                            ? current.leaving
                            : current.shown;

                    return {
                        shown: to,
                        leaving: still || seen === to ? null : seen,
                        changed: true,
                        phase: gradual ? 'measure' : 'swap',
                        delays: noDelays,
                    };
                });
            });
        },
        [pieces, count, fetchPicture],
    );

    // Narrower: the new piece is in the page and not yet drawn. Its height
    // is read, and the change put in order (above).
    useLayoutEffect(() => {
        if (show.phase !== 'measure') {
            return;
        }

        const element = view.current;
        const animate = motionAnimate();

        resizing.current?.stop();
        resizing.current = null;

        if (!element || !animate) {
            setShow((current) => ({ ...current, phase: 'swap' }));

            return;
        }

        element.style.height = '';
        element.style.overflow = '';

        const from = startHeight.current;
        const to = element.getBoundingClientRect().height;
        const tokens = readMotionTokens(element);
        const base = tokens.duration.base * 1000;
        const phase: Phase =
            to > from + 1 ? 'grow' : to < from - 1 ? 'shrink' : 'swap';
        const slow = tokens.duration.slow * 1000;
        // Taller: the new picture is shown at once if the box as it is
        // already holds it, else once the box has grown; its words, once
        // the box has grown. Shorter: the words wait for the old picture to
        // have gone, since it may stand where they are.
        const stage = element.querySelector('[data-slot="featured-stage"]');
        const fits =
            stage !== null && stage.getBoundingClientRect().height <= from + 1;
        const delays: Delays =
            phase === 'grow'
                ? { picture: fits ? 0 : slow, words: slow }
                : phase === 'shrink'
                  ? { picture: 0, words: base }
                  : noDelays;

        showsAt.current = performance.now() + delays.picture;

        if (phase !== 'swap') {
            // Held at the height it had, and nothing that overflows it
            // seen meanwhile (only what is not shown yet ever does).
            element.style.height = `${from}px`;
            element.style.overflow = 'clip';

            const running = animate(
                element,
                { height: [`${from}px`, `${to}px`] },
                {
                    duration: tokens.duration.slow,
                    delay: phase === 'shrink' ? tokens.duration.base : 0,
                    ease: tokens.ease.standard,
                },
            );
            const playing = { stop: () => running.stop() };

            resizing.current = playing;
            // Then its height is its own again, following its contents.
            void running.then(() => {
                if (resizing.current === playing) {
                    element.style.height = '';
                    element.style.overflow = '';
                    resizing.current = null;
                }
            });
        }

        setShow((current) => ({ ...current, phase, delays }));
    }, [show.phase, show.shown]);

    // Stopped with the section: its view is let go of.
    useEffect(
        () => () => {
            resizing.current?.stop();
        },
        [],
    );

    // Fewer pieces than before (the page's data was read again).
    const shown = Math.min(show.shown, count - 1);
    const marked = Math.min(chosen, count - 1);
    const next = count > 1 ? pieces[(shown + 1) % count] : undefined;

    useEffect(() => {
        if (!next) {
            return;
        }

        const fetchNext = () => void fetchPicture(next);

        if (typeof window.requestIdleCallback === 'function') {
            const idle = window.requestIdleCallback(fetchNext, {
                timeout: 4000,
            });

            return () => window.cancelIdleCallback(idle);
        }

        const timer = window.setTimeout(fetchNext, 2000);

        return () => window.clearTimeout(timer);
    }, [next, fetchPicture]);

    if (count === 0) {
        return null;
    }

    const onKeyDown = (event: KeyboardEvent) => {
        const to = {
            ArrowRight: marked + 1,
            ArrowLeft: marked - 1,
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
        buttons.current[(to + count) % count]?.focus();
        choose(to);
    };

    // As tall as the tallest piece needs, so no piece changes its height;
    // and no taller than the pictures are, which are never enlarged.
    const tallest = Math.min(
        ...pieces.map(({ picture }) => picture.width / picture.height),
    );
    const highest = Math.max(...pieces.map(({ picture }) => picture.height));
    const maxHeight = `min(${stageMaxHeight}, ${highest}px)`;
    // Narrower, the stage's proportions for one piece: the piece's, but
    // never flatter than 4:3 (a floor of three quarters of the stage's
    // width) and never taller than the desktop stage.
    const ownStage = ({ picture }: FeaturedPieceData) =>
        Math.max(tallest, Math.min(picture.width / picture.height, 4 / 3));
    const leaving =
        show.leaving !== null && show.leaving !== shown
            ? pieces[show.leaving]
            : undefined;
    // While the new piece is put in and measured, nothing of it is drawn
    // and nothing animates yet; the frame after, it is.
    const measuring = show.phase === 'measure';
    const animated = show.changed && !measuring;
    const after = (delay: number): CSSProperties | undefined =>
        animated && delay > 0
            ? { animationDelay: `${delay}ms`, animationFillMode: 'both' }
            : undefined;

    const words = (piece: FeaturedPieceData) => (
        <>
            <h2 className="text-h2 text-balance">{piece.title}</h2>
            {piece.summary && (
                <p className="max-w-prose text-body text-muted-foreground">
                    {piece.summary}
                </p>
            )}
            <CommerceFlags original={piece.original} print={piece.print} />
            <MoreLink href={piece.href}>View the piece</MoreLink>
        </>
    );

    /*
     * The picker: under the section's name on a phone, above the picture;
     * from `lg` it closes the words' column, level with the foot of the
     * stage. Between the two copies of the words in the page, as it is
     * seen at either width.
     */
    const picker = count > 1 && (
        <div
            role="group"
            aria-label="Featured pieces"
            data-slot="featured-picker"
            className="-mx-1 flex flex-wrap gap-1 pb-1 lg:col-span-5 lg:col-start-1 lg:row-start-2"
            onKeyDown={onKeyDown}
        >
            {pieces.map((piece, index) => (
                <button
                    key={piece.slug}
                    ref={(element) => {
                        buttons.current[index] = element;
                    }}
                    type="button"
                    aria-label={`${piece.title}, ${index + 1} of ${count}`}
                    aria-current={index === marked ? 'true' : undefined}
                    tabIndex={index === marked ? 0 : -1}
                    onClick={() => choose(index)}
                    onPointerEnter={() => void fetchPicture(piece)}
                    onFocus={() => void fetchPicture(piece)}
                    className={cn(
                        'group/pick relative flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-tile opacity-60 transition-opacity hover:opacity-100 focus-visible:opacity-100 aria-[current=true]:cursor-default aria-[current=true]:opacity-100 xl:size-14',
                        focusRing,
                        'outline-offset-0',
                    )}
                >
                    <span className="flex size-9 items-center justify-center xl:size-12">
                        <ArtworkThumbnail
                            fit="contain"
                            thumbnail={{
                                ...piece.image,
                                alt: '',
                            }}
                            sizes="(min-width: 1280px) 3rem, 2.25rem"
                            draggable={false}
                        />
                    </span>
                    <span
                        aria-hidden="true"
                        className="absolute inset-x-1.5 -bottom-1 h-0.5 rounded-full bg-foreground opacity-0 transition-opacity group-aria-[current=true]/pick:opacity-100"
                    />
                </button>
            ))}
        </div>
    );

    return (
        <Panel asChild className={cn('mx-auto max-w-[84rem]', className)}>
            <section
                aria-labelledby={id}
                data-slot="featured-pieces"
                className="grid gap-8 lg:grid-cols-12 lg:grid-rows-[1fr_auto] lg:gap-x-8 xl:gap-x-10"
            >
                <div
                    className={cn(
                        'contents lg:col-span-5 lg:col-start-1 lg:row-start-1 lg:flex lg:flex-col lg:gap-4',
                        count === 1 && 'lg:row-span-2 lg:self-center',
                    )}
                >
                    <Eyebrow id={id} className="-mb-4 lg:mb-0">
                        {eyebrow}
                    </Eyebrow>

                    {/*
                     * From `lg`: every piece's words in the one place, the
                     * shown piece's alone to be seen, read or reached: the
                     * place is as tall as the longest, whichever is shown.
                     */}
                    <div className="grid max-lg:hidden">
                        {pieces.map((piece, index) => (
                            <div
                                key={piece.slug}
                                data-slot="featured-words"
                                data-shown={index === shown ? '' : undefined}
                                className={cn(
                                    'col-start-1 row-start-1 flex flex-col gap-4',
                                    index !== shown && 'invisible',
                                    index === shown &&
                                        show.changed &&
                                        `animate-in fade-in-0 slide-in-from-bottom-[length:var(--motion-distance-sm)] ${timing}`,
                                )}
                            >
                                {words(piece)}
                            </div>
                        ))}
                    </div>

                    {count > 1 && (
                        <p
                            aria-live="polite"
                            aria-atomic="true"
                            className="sr-only"
                        >
                            {show.changed &&
                                `Showing ${pieces[shown].title}, ${shown + 1} of ${count}`}
                        </p>
                    )}
                </div>

                {picker}

                {/*
                 * Narrower, the picture and the shown piece's words, whose
                 * height eases when another piece is chosen; from `lg` it
                 * is not a box of its own, and the stage takes its place
                 * in the section's grid.
                 */}
                <div
                    ref={view}
                    data-slot="featured-view"
                    className="flex flex-col gap-8 lg:contents"
                >
                    {/*
                     * The stage measures itself (a size container), so each
                     * picture is drawn as large as fits inside it, whole, at
                     * its own proportions and never larger than it is.
                     */}
                    <div
                        data-slot="featured-stage"
                        className="relative aspect-(--featured-stage-narrow) w-full lg:col-span-7 lg:col-start-6 lg:row-span-2 lg:row-start-1 lg:aspect-(--featured-stage) lg:self-center"
                        style={
                            {
                                '--featured-stage': String(tallest),
                                '--featured-stage-narrow': String(
                                    ownStage(pieces[shown]),
                                ),
                                maxHeight,
                                containerType: 'size',
                            } as CSSProperties
                        }
                    >
                        {/*
                         * The picture going: narrower, in the box the stage
                         * had for it, so that it stays where it was while
                         * the stage takes the new piece's size.
                         */}
                        {leaving && (
                            <div
                                key={leaving.slug}
                                aria-hidden="true"
                                className={cn(
                                    'pointer-events-none absolute flex items-center justify-center max-lg:inset-x-0 max-lg:top-0 max-lg:aspect-(--featured-stage-leaving) lg:inset-0',
                                    !measuring &&
                                        `animate-out fade-out-0 fill-mode-forwards ${timing}`,
                                )}
                                style={
                                    {
                                        '--featured-stage-leaving': String(
                                            ownStage(leaving),
                                        ),
                                        maxHeight,
                                        containerType: 'size',
                                        ...after(show.delays.picture),
                                    } as CSSProperties
                                }
                                onAnimationEnd={() =>
                                    setShow((current) => ({
                                        ...current,
                                        leaving: null,
                                    }))
                                }
                            >
                                <StagePicture
                                    picture={{ ...leaving.picture, alt: '' }}
                                />
                            </div>
                        )}
                        <div
                            key={pieces[shown].slug}
                            className={cn(
                                'absolute inset-0 flex items-center justify-center',
                                measuring && 'opacity-0',
                                animated && `animate-in fade-in-0 ${timing}`,
                            )}
                            style={after(show.delays.picture)}
                        >
                            <SiteLink
                                href={pieces[shown].href}
                                className={cn('block rounded-tile', focusRing)}
                            >
                                <StagePicture picture={pieces[shown].picture} />
                            </SiteLink>
                        </div>
                    </div>

                    {/* Narrower: the shown piece's words, under its picture. */}
                    <div
                        key={pieces[shown].slug}
                        data-slot="featured-words"
                        data-shown=""
                        className={cn(
                            'flex flex-col gap-4 lg:hidden',
                            measuring && 'opacity-0',
                            animated &&
                                `animate-in fade-in-0 slide-in-from-bottom-[length:var(--motion-distance-sm)] ${timing}`,
                        )}
                        style={after(show.delays.words)}
                    >
                        {words(pieces[shown])}
                    </div>
                </div>
            </section>
        </Panel>
    );
}

/**
 * One picture on the stage: as wide as the stage, or as its height allows
 * at the picture's proportions, or as the picture is, whichever is least.
 */
function StagePicture({ picture }: { picture: ArtworkImageData }) {
    return (
        <img
            src={picture.src}
            srcSet={picture.srcSet}
            sizes={pictureSizes(picture)}
            width={picture.width}
            height={picture.height}
            alt={picture.alt}
            loading="eager"
            decoding="async"
            className="block h-auto"
            style={{
                width: `min(100cqw, calc(100cqh * ${picture.width / picture.height}), ${picture.width}px)`,
            }}
        />
    );
}
