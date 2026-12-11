import {
    Children,
    isValidElement,
    useLayoutEffect,
    useRef,
    useState,
} from 'react';
import type { ComponentProps, CSSProperties } from 'react';
import { cn } from '@/lib/utils';

type MasonryGridProps = ComponentProps<'ul'> & {
    /**
     * The most columns there are, however wide the grid: 3 unless there
     * are fewer items than that to show, when a list may ask for as many
     * columns as it has items so that none stands beside an empty place.
     */
    columns?: 1 | 2 | 3;
    /**
     * For items with sentences in them: one column until the grid is
     * 28rem wide, so a phone shows them one under another. Left out, the
     * second column comes at 18.75rem (a 360-pixel phone), which suits a
     * picture and a line of words.
     */
    roomy?: boolean;
};

/**
 * How many columns at which width of the container, by the most allowed:
 * the second from 18.75rem, the third from 48rem.
 */
const columnsUpTo = {
    1: '[--masonry-columns:1]',
    2: '[--masonry-columns:1] @[18.75rem]:[--masonry-columns:2]',
    3: '[--masonry-columns:1] @[18.75rem]:[--masonry-columns:2] @3xl:[--masonry-columns:3]',
};

/** The same for `roomy` items: the second column from 28rem. */
const roomyColumnsUpTo = {
    1: '[--masonry-columns:1]',
    2: '[--masonry-columns:1] @md:[--masonry-columns:2]',
    3: '[--masonry-columns:1] @md:[--masonry-columns:2] @3xl:[--masonry-columns:3]',
};

type Layout = {
    /** Each item's column and its distance from the top, in pixels. */
    places: { column: number; top: number }[];
    height: number;
};

function sameLayout(a: Layout | null, b: Layout): boolean {
    return (
        a !== null &&
        a.height === b.height &&
        a.places.length === b.places.length &&
        a.places.every(
            (place, index) =>
                place.column === b.places[index].column &&
                place.top === b.places[index].top,
        )
    );
}

/**
 * An item's height as laid out, with its fraction of a pixel: whole-pixel
 * heights added up down a column put the last pieces a pixel or two off,
 * differently after each change of width. Read from the computed style
 * (the border box, as every element here is sized), not from
 * getBoundingClientRect, which a page still scaling into view would
 * shrink.
 */
function heightOf(item: HTMLElement): number {
    const height = Number.parseFloat(window.getComputedStyle(item).height);

    return Number.isFinite(height) ? height : item.offsetHeight;
}

/** One column's width, from the grid's own width, columns and gap. */
const columnWidth =
    'calc((100% - (var(--masonry-columns) - 1) * var(--masonry-gap)) / var(--masonry-columns))';

/**
 * A masonry of whole items: one column in a very narrow space, two from
 * 18.75rem of available width (a 360-pixel phone; from 28rem with `roomy`),
 * three from 48rem (or fewer, with `columns`).
 * The columns follow the width of the grid's container, not the window, so
 * the grid fits a panel or a sidebar too.
 *
 * Each child becomes a list item, in the order given, and goes to the
 * column that is shortest so far. Reading and tab order therefore run
 * across the rows, the columns end level with each other, and an item
 * never moves when more are added after it: its place depends only on the
 * items before it.
 *
 * The number of columns and the gap are CSS (container queries); the
 * places are worked out from the items' measured heights before the first
 * paint and again whenever the grid or an item changes size. Items added
 * later fade in.
 */
export function MasonryGrid({
    columns = 3,
    roomy = false,
    className,
    children,
    ...props
}: MasonryGridProps) {
    const list = useRef<HTMLUListElement>(null);
    const [layout, setLayout] = useState<Layout | null>(null);
    const items = Children.toArray(children);
    const [countAtFirst] = useState(items.length);
    const keys = items
        .map((child, index) => (isValidElement(child) ? child.key : index))
        .join(' ');

    useLayoutEffect(() => {
        const element = list.current;

        if (!element) {
            return;
        }

        let frame = 0;

        const measure = () => {
            const style = window.getComputedStyle(element);
            const columns = Math.max(
                1,
                Number(style.getPropertyValue('--masonry-columns')) || 1,
            );
            const gap = Number.parseFloat(style.columnGap) || 0;
            const heights = Array.from({ length: columns }, () => 0);
            const places = Array.from(element.children, (item) => {
                let column = 0;

                for (let index = 1; index < columns; index++) {
                    if (heights[index] < heights[column]) {
                        column = index;
                    }
                }

                const top = heights[column];
                heights[column] = top + heightOf(item as HTMLElement) + gap;

                return { column, top };
            });
            const next = {
                places,
                height: Math.max(0, Math.max(...heights) - gap),
            };

            setLayout((current) =>
                sameLayout(current, next) ? current : next,
            );
        };

        measure();

        // Later changes of size (the container, a font arriving) are
        // measured on the next frame, outside the observer's own turn.
        const observer = new ResizeObserver(() => {
            window.cancelAnimationFrame(frame);
            frame = window.requestAnimationFrame(measure);
        });

        observer.observe(element);
        for (const item of element.children) {
            observer.observe(item);
        }

        return () => {
            observer.disconnect();
            window.cancelAnimationFrame(frame);
        };
    }, [keys]);

    return (
        <div className="@container">
            <ul
                ref={list}
                className={cn(
                    (roomy ? roomyColumnsUpTo : columnsUpTo)[columns],
                    '[--masonry-gap:--spacing(3.5)] @3xl:[--masonry-gap:--spacing(7)]',
                    'gap-x-(--masonry-gap)',
                    // Until the places are known (in HTML rendered on the
                    // server, where there is any, and for the first
                    // render): rows of the same columns, so the first row
                    // is already where it will stay.
                    layout
                        ? 'relative'
                        : 'grid grid-cols-[repeat(var(--masonry-columns),minmax(0,1fr))] items-start gap-y-(--masonry-gap)',
                    className,
                )}
                style={layout ? { height: layout.height } : undefined}
                {...props}
            >
                {items.map((child, index) => {
                    const place = layout?.places[index];
                    const style: CSSProperties | undefined = layout
                        ? {
                              position: 'absolute',
                              width: columnWidth,
                              top: place?.top ?? 0,
                              left: `calc(${place?.column ?? 0} * (100% + var(--masonry-gap)) / var(--masonry-columns))`,
                              // Added a moment ago and not yet measured.
                              visibility: place ? undefined : 'hidden',
                          }
                        : undefined;

                    return (
                        <li
                            key={isValidElement(child) ? child.key : index}
                            style={style}
                            className={cn(
                                !layout && 'min-w-0',
                                index >= countAtFirst &&
                                    'animate-in ease-standard animation-duration-slow fade-in-0',
                            )}
                        >
                            {child}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
