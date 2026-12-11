import { useCallback, useEffect, useRef, useState } from 'react';
import type { CSSProperties, KeyboardEvent } from 'react';
import { ArtworkThumbnail } from '@/components/site/artwork-thumbnail';
import type { ThumbnailData } from '@/components/site/artwork-thumbnail';
import { CommerceFlags } from '@/components/site/commerce-flags';
import { Eyebrow } from '@/components/site/eyebrow';
import { Panel } from '@/components/site/panel';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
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
    /**
     * EXPERIMENT (the design audit's AU-42, `D-240`): how the section is
     * arranged below `lg`. `fixed`, the default and the only arrangement
     * the site itself uses, is the approved one described below.
     * `adaptive` is shown only on the comparison page
     * (/styleguide/featured-comparison, not in production) for the owner
     * to judge: the picker stands directly under the section's name, above
     * the picture; only the shown piece's words take room; and the stage
     * is as tall as the shown piece needs, between three quarters of its
     * width and the fixed arrangement's height, easing from one height to
     * the next (`slow`; at once under reduced motion). From `lg` it looks
     * exactly as `fixed` does; the picker comes first in the page there
     * too, so that what is read and what is seen agree on a phone.
     */
    narrow?: 'fixed' | 'adaptive';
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

const timing = 'ease-standard animation-duration-base';

/**
 * The home page's featured pieces, one at a time, chosen by the visitor
 * (never by a timer): the section's name, the chosen piece's title,
 * description, what can be bought of it and the way to its page, the
 * picker in the section's lower left corner, and beside them the piece's
 * cover photograph, whole.
 *
 * - **The picker** is there with two pieces or more: a group named
 *   "Featured pieces" of small pictures, one button each ("Title, 2 of
 *   4"), the chosen one `aria-current="true"`, at full strength and
 *   underlined. It is one stop for the keyboard: Left and Right go round,
 *   Home and End to the ends, and the focus follows. What is then shown is
 *   said politely to a screen reader.
 * - **Where things stand.** From `lg` the words begin level with the top
 *   of the stage and the picker ends level with its foot, in a column of
 *   five twelfths beside the picture's seven. Narrower, the section's
 *   name, the picture, the words and then the picker follow one another
 *   (the words' column is `contents` there, and its parts are ordered). With one piece there
 *   is no picker, and the words are centred beside the picture.
 * - **Nothing moves when another piece is chosen.** The stage is as tall
 *   as the tallest of the pieces needs at this width (never more than
 *   34rem or 72% of the screen's height) and every piece's words stand in the same place, so
 *   the section keeps one size whichever piece is shown.
 * - **Pictures.** Only the first piece's is in the page at first. The
 *   next is fetched when the browser is idle, and any other when its
 *   button is pointed at or focused. A chosen piece replaces the one on
 *   show, words and picture together, once its picture has been decoded.
 * - **Motion:** the picture fades in as the one before fades out, and the
 *   words fade in rising a little (`base`); nothing under reduced motion
 *   (docs/motion.md).
 */
export function FeaturedPieces({
    pieces,
    eyebrow = 'Featured',
    id = 'featured-title',
    narrow = 'fixed',
    className,
}: FeaturedPiecesProps) {
    const adaptive = narrow === 'adaptive';
    const count = pieces.length;
    /** The piece the picker marks: at once. */
    const [chosen, setChosen] = useState(0);
    /** The piece on show, the one it is replacing, and whether any was chosen yet. */
    const [show, setShow] = useState<{
        shown: number;
        leaving: number | null;
        changed: boolean;
    }>({ shown: 0, leaving: null, changed: false });
    const wanted = useRef(0);
    const asked = useRef(new Map<string, HTMLImageElement>());
    const arrived = useRef(new Set<string>());
    const buttons = useRef<(HTMLButtonElement | null)[]>([]);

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

                setShow((current) =>
                    current.shown === to
                        ? current
                        : {
                              shown: to,
                              leaving: reducedMotion() ? null : current.shown,
                              changed: true,
                          },
                );
            });
        },
        [pieces, count, fetchPicture],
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
    const leaving =
        show.leaving !== null && show.leaving !== shown
            ? pieces[show.leaving]
            : undefined;
    // EXPERIMENT (`narrow="adaptive"`): the stage's own proportions for
    // one piece below `lg`: the piece's, but never flatter than 4:3 (a
    // floor of three quarters of the stage's width) and never taller than
    // the fixed stage.
    const ownStage = ({ picture }: FeaturedPieceData) =>
        Math.max(tallest, Math.min(picture.width / picture.height, 4 / 3));
    // The picture's width there, which does not depend on the stage's
    // height at the moment: it keeps its size while the stage eases.
    const narrowWidth = (piece: FeaturedPieceData) => {
        const { width, height } = piece.picture;
        const ratio = width / height;

        return adaptive
            ? `min(100cqw, calc(100cqw * ${ratio / ownStage(piece)}), calc(min(${stageMaxHeight}, ${highest}px) * ${ratio}), ${width}px)`
            : undefined;
    };

    /*
     * The picker closes the words' column, level with the foot of the
     * stage; on a phone it closes the section, under the words. After the
     * words in the page, as it is seen. (EXPERIMENT, `narrow="adaptive"`:
     * second on a phone, under the section's name, and first in the page.)
     */
    const picker = count > 1 && (
        <div
            role="group"
            aria-label="Featured pieces"
            data-slot="featured-picker"
            className={
                adaptive
                    ? 'order-2 -mx-1 flex flex-wrap gap-1 pb-1 lg:order-none lg:col-span-5 lg:col-start-1 lg:row-start-2'
                    : 'order-last -mx-1 flex flex-wrap gap-1 pb-1 lg:order-none lg:col-span-5 lg:col-start-1 lg:row-start-2'
            }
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
                {adaptive && picker}

                <div
                    className={cn(
                        'contents lg:col-span-5 lg:col-start-1 lg:row-start-1 lg:flex lg:flex-col lg:gap-4',
                        count === 1 && 'lg:row-span-2 lg:self-center',
                    )}
                >
                    <Eyebrow
                        id={id}
                        className="order-1 -mb-4 lg:order-none lg:mb-0"
                    >
                        {eyebrow}
                    </Eyebrow>

                    {/*
                     * Every piece's words in the one place, the shown
                     * piece's alone to be seen, read or reached: the place
                     * is as tall as the longest, whichever is shown.
                     */}
                    <div
                        className={
                            adaptive
                                ? 'order-4 grid lg:order-none'
                                : 'order-3 grid lg:order-none'
                        }
                    >
                        {pieces.map((piece, index) => (
                            <div
                                key={piece.slug}
                                data-slot="featured-words"
                                data-shown={index === shown ? '' : undefined}
                                className={cn(
                                    'col-start-1 row-start-1 flex flex-col gap-4',
                                    index !== shown && 'invisible',
                                    index !== shown &&
                                        adaptive &&
                                        'max-lg:hidden',
                                    index === shown &&
                                        show.changed &&
                                        `animate-in fade-in-0 slide-in-from-bottom-[length:var(--motion-distance-sm)] ${timing}`,
                                )}
                            >
                                <h2 className="text-h2 text-balance">
                                    {piece.title}
                                </h2>
                                {piece.summary && (
                                    <p className="max-w-prose text-body text-muted-foreground">
                                        {piece.summary}
                                    </p>
                                )}
                                <CommerceFlags
                                    original={piece.original}
                                    print={piece.print}
                                />
                                <MoreLink href={piece.href}>
                                    View the piece
                                </MoreLink>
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

                {!adaptive && picker}

                {/*
                 * The stage measures itself (a size container), so each
                 * picture is drawn as large as fits inside it, whole, at
                 * its own proportions and never larger than it is.
                 */}
                <div
                    data-slot="featured-stage"
                    className={
                        adaptive
                            ? 'relative order-3 aspect-(--featured-stage-narrow) w-full max-lg:overflow-clip motion-safe:max-lg:transition-[aspect-ratio] motion-safe:max-lg:duration-slow motion-safe:max-lg:ease-standard lg:order-none lg:col-span-7 lg:col-start-6 lg:row-span-2 lg:row-start-1 lg:aspect-(--featured-stage) lg:self-center'
                            : 'relative order-2 w-full lg:order-none lg:col-span-7 lg:col-start-6 lg:row-span-2 lg:row-start-1 lg:self-center'
                    }
                    style={
                        adaptive
                            ? ({
                                  '--featured-stage': String(tallest),
                                  '--featured-stage-narrow': String(
                                      ownStage(pieces[shown]),
                                  ),
                                  maxHeight: `min(${stageMaxHeight}, ${highest}px)`,
                                  containerType: 'size',
                              } as CSSProperties)
                            : {
                                  aspectRatio: String(tallest),
                                  maxHeight: `min(${stageMaxHeight}, ${highest}px)`,
                                  containerType: 'size',
                              }
                    }
                >
                    {leaving && (
                        <div
                            key={leaving.slug}
                            aria-hidden="true"
                            className={cn(
                                'pointer-events-none absolute inset-0 flex animate-out items-center justify-center fade-out-0 fill-mode-forwards',
                                timing,
                            )}
                            onAnimationEnd={() =>
                                setShow((current) => ({
                                    ...current,
                                    leaving: null,
                                }))
                            }
                        >
                            <StagePicture
                                picture={{ ...leaving.picture, alt: '' }}
                                narrowWidth={narrowWidth(leaving)}
                            />
                        </div>
                    )}
                    <div
                        key={pieces[shown].slug}
                        className={cn(
                            'absolute inset-0 flex items-center justify-center',
                            show.changed && `animate-in fade-in-0 ${timing}`,
                        )}
                    >
                        <SiteLink
                            href={pieces[shown].href}
                            className={cn('block rounded-tile', focusRing)}
                        >
                            <StagePicture
                                picture={pieces[shown].picture}
                                narrowWidth={narrowWidth(pieces[shown])}
                            />
                        </SiteLink>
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
function StagePicture({
    picture,
    narrowWidth,
}: {
    picture: ArtworkImageData;
    /** EXPERIMENT (`narrow="adaptive"`): the width below `lg`. */
    narrowWidth?: string;
}) {
    const width = `min(100cqw, calc(100cqh * ${picture.width / picture.height}), ${picture.width}px)`;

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
            className={cn(
                'block h-auto',
                narrowWidth !== undefined &&
                    'w-(--featured-picture-narrow) lg:w-(--featured-picture)',
            )}
            style={
                narrowWidth !== undefined
                    ? ({
                          '--featured-picture': width,
                          '--featured-picture-narrow': narrowWidth,
                      } as CSSProperties)
                    : { width }
            }
        />
    );
}
