import type {
    FocusEvent as ReactFocusEvent,
    KeyboardEvent as ReactKeyboardEvent,
    MouseEvent as ReactMouseEvent,
} from 'react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { focusRing } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { SiteThemeOption } from '@/types';

type SiteThemePickerProps = {
    themes: readonly SiteThemeOption[];
    /** Slug of the theme currently shown. */
    active: string;
    onSelect: (slug: string) => void;
    className?: string;
};

/**
 * `opening` and `closing` are the pill mounted in its collapsed shape: for
 * the instant before it grows, and while it shrinks back.
 */
type Phase = 'closed' | 'opening' | 'open' | 'closing';

/** Least distance, in pixels, kept between the open pill and an edge. */
const EDGE_MARGIN = 8;

const pillChrome =
    'items-center rounded-full border border-border/80 bg-card/85 px-1.5 py-1 backdrop-blur-xs';

/**
 * The left and right edges the open pill must stay inside: the window, and
 * any ancestor that clips what leaves it (the footer hides its overflow).
 */
function clipEdges(element: HTMLElement): { left: number; right: number } {
    let left = 0;
    let right = document.documentElement.clientWidth;

    for (
        let node = element.parentElement;
        node !== null;
        node = node.parentElement
    ) {
        if (getComputedStyle(node).overflowX === 'visible') {
            continue;
        }

        const rect = node.getBoundingClientRect();
        left = Math.max(left, rect.left);
        right = Math.min(right, rect.right);
    }

    return { left, right };
}

function ThemeDot({
    swatch,
    selected = false,
}: {
    swatch: string;
    selected?: boolean;
}) {
    return (
        <span
            aria-hidden="true"
            style={{ backgroundColor: swatch }}
            data-selected={selected ? '' : undefined}
            // The rim is a hairline in the light themes. In the dark one
            // it is drawn stronger (AU-13): that theme's own swatch is
            // nearly the footer's colour, and the closed picker is this
            // one dot. `site-theme-dot` (app.css) keeps the swatches'
            // colours and the mark on the chosen one in forced colours.
            className={cn(
                'site-theme-dot block size-3.5 rounded-full border border-foreground/25 transition-transform duration-fast motion-safe:group-hover:scale-110 dark:border-foreground/70',
                selected &&
                    'ring-2 ring-foreground ring-offset-2 ring-offset-card',
            )}
        />
    );
}

/**
 * The public footer's theme picker: one coloured dot, the theme now shown.
 * Pressing it opens a compact horizontal pill of dots, one per theme (its
 * colour from config/site.php, `swatch`), with a crisp ring around the
 * active one. The pill lies over the page, anchored to the dot, so nothing
 * around it moves: it grows to the right where there is room, and turns or
 * shifts to stay inside the window and the footer. It closes when a theme
 * is chosen, on Escape, on a press outside it and when focus leaves it.
 */
export function SiteThemePicker({
    themes,
    active,
    onSelect,
    className,
}: SiteThemePickerProps) {
    const [phase, setPhase] = useState<Phase>('closed');
    const rootRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const pillRef = useRef<HTMLDivElement>(null);
    const pillId = useId();
    const expanded = phase === 'opening' || phase === 'open';

    /**
     * Put the pill where it fits, and note the shape it grows from and
     * shrinks to: the part of it that lies over the dot. Written straight
     * to the element, because both must be in place before it opens.
     */
    const place = useCallback(() => {
        const root = rootRef.current;
        const pill = pillRef.current;

        if (!root || !pill) {
            return;
        }

        const anchor = root.getBoundingClientRect();
        const width = pill.offsetWidth;
        const edges = clipEdges(root);
        const least = edges.left + EDGE_MARGIN;
        const most = edges.right - EDGE_MARGIN - width;
        // To the right of the dot; to its left where that would not fit;
        // and, where neither fits, as near as the edges allow.
        let left = anchor.left <= most ? anchor.left : anchor.right - width;
        left = Math.max(least, Math.min(left, most));

        const offset = Math.round(left - anchor.left);
        const before = Math.max(0, -offset);
        const after = Math.max(0, width - anchor.width + offset);

        pill.style.left = `${offset}px`;
        pill.style.setProperty(
            '--site-theme-picker-collapsed',
            `inset(0 ${after}px 0 ${before}px round 9999px)`,
        );
    }, []);

    const open = useCallback(() => {
        setPhase((current) =>
            current === 'closed' || current === 'closing' ? 'opening' : current,
        );
    }, []);

    const close = useCallback((returnFocus: boolean) => {
        if (returnFocus) {
            triggerRef.current?.focus({ preventScroll: true });
        }

        setPhase((current) =>
            current === 'opening' || current === 'open' ? 'closing' : current,
        );
    }, []);

    // Opening: place the collapsed pill, let the browser take note of that
    // shape so there is something to grow from, then open it and give
    // focus to the active dot.
    useEffect(() => {
        if (phase !== 'opening') {
            return;
        }

        const pill = pillRef.current;

        place();
        pill?.getBoundingClientRect();
        pill?.querySelector<HTMLButtonElement>(
            'button[aria-pressed="true"]',
        )?.focus({ preventScroll: true });
        setPhase('open');
    }, [phase, place]);

    // Closing: remove the pill once it has shrunk back. With reduced motion
    // (the rule at the end of app.css) there is no transition to wait for.
    useEffect(() => {
        if (phase !== 'closing') {
            return;
        }

        const pill = pillRef.current;
        const finish = () => {
            if (pill?.contains(document.activeElement)) {
                triggerRef.current?.focus({ preventScroll: true });
            }

            setPhase((current) => (current === 'closing' ? 'closed' : current));
        };
        const seconds = pill
            ? parseFloat(getComputedStyle(pill).transitionDuration)
            : 0;

        if (!pill || !(seconds > 0)) {
            finish();

            return;
        }

        const onEnd = (event: TransitionEvent) => {
            if (event.target === pill && event.propertyName === 'opacity') {
                finish();
            }
        };
        const timer = window.setTimeout(finish, seconds * 1000 + 100);

        pill.addEventListener('transitionend', onEnd);

        return () => {
            window.clearTimeout(timer);
            pill.removeEventListener('transitionend', onEnd);
        };
    }, [phase]);

    // While open: a press anywhere else closes it, and it keeps its place
    // when the window changes size.
    useEffect(() => {
        if (!expanded) {
            return;
        }

        const onPointerDown = (event: PointerEvent) => {
            if (
                event.target instanceof Node &&
                !rootRef.current?.contains(event.target)
            ) {
                close(false);
            }
        };

        document.addEventListener('pointerdown', onPointerDown);
        window.addEventListener('resize', place);

        return () => {
            document.removeEventListener('pointerdown', onPointerDown);
            window.removeEventListener('resize', place);
        };
    }, [expanded, close, place]);

    if (themes.length < 2) {
        return null;
    }

    const current =
        themes.find((option) => option.slug === active) ?? themes[0];

    const onKeyDown = (event: ReactKeyboardEvent<HTMLDivElement>) => {
        if (event.key === 'Escape' && expanded) {
            event.preventDefault();
            close(true);
        }
    };

    // Focus that leaves the picker closes it: to another control, or out of
    // the page past the last dot (the browser names no next element then,
    // and the document's focus falls back to the body). The window itself
    // losing focus does not: the dot is still the document's focus.
    const onBlur = (event: ReactFocusEvent<HTMLDivElement>) => {
        const root = event.currentTarget;
        const next = event.relatedTarget;

        if (!expanded || (next !== null && root.contains(next))) {
            return;
        }

        if (next !== null) {
            close(false);

            return;
        }

        window.requestAnimationFrame(() => {
            if (!root.contains(document.activeElement)) {
                close(false);
            }
        });
    };

    const onPillKeyDown = (event: ReactKeyboardEvent<HTMLDivElement>) => {
        const dots = Array.from(
            event.currentTarget.querySelectorAll<HTMLButtonElement>('button'),
        );
        const index = dots.findIndex((dot) => dot === document.activeElement);
        let next: number;

        switch (event.key) {
            case 'ArrowRight':
            case 'ArrowDown':
                next = (index + 1) % dots.length;
                break;
            case 'ArrowLeft':
            case 'ArrowUp':
                next = (index - 1 + dots.length) % dots.length;
                break;
            case 'Home':
                next = 0;
                break;
            case 'End':
                next = dots.length - 1;
                break;
            default:
                return;
        }

        event.preventDefault();
        dots[next]?.focus({ preventScroll: true });
    };

    // A press on the pill between two dots would take focus from the dots
    // and so close it.
    const onPillMouseDown = (event: ReactMouseEvent<HTMLDivElement>) => {
        if (event.target === event.currentTarget) {
            event.preventDefault();
        }
    };

    return (
        <div
            ref={rootRef}
            data-slot="site-theme-picker"
            data-state={expanded ? 'open' : 'closed'}
            onKeyDown={onKeyDown}
            onBlur={onBlur}
            className={cn('relative inline-flex text-shadow-none', className)}
        >
            <button
                ref={triggerRef}
                type="button"
                aria-label={`Site theme: ${current.name}. Change theme`}
                aria-expanded={expanded}
                aria-controls={phase === 'closed' ? undefined : pillId}
                title="Change theme"
                tabIndex={expanded ? -1 : undefined}
                data-state={expanded ? 'open' : 'closed'}
                onClick={() => (expanded ? close(false) : open())}
                className={cn(
                    'group inline-flex cursor-pointer transition-[opacity,background-color] duration-fast hover:bg-card data-[state=open]:opacity-0',
                    pillChrome,
                    focusRing,
                )}
            >
                <span className="inline-flex size-6 items-center justify-center">
                    <ThemeDot swatch={current.swatch} />
                </span>
            </button>
            {phase !== 'closed' && (
                <div
                    ref={pillRef}
                    id={pillId}
                    role="group"
                    aria-label="Site theme"
                    data-state={phase === 'open' ? 'open' : 'closed'}
                    onKeyDown={onPillKeyDown}
                    onMouseDown={onPillMouseDown}
                    className={cn(
                        'absolute top-0 left-0 z-10 inline-flex w-max gap-0.5 transition-[clip-path,opacity] duration-base ease-enter [clip-path:inset(-0.5rem_round_9999px)] data-[state=closed]:pointer-events-none data-[state=closed]:opacity-0 data-[state=closed]:duration-fast data-[state=closed]:ease-exit data-[state=closed]:[clip-path:var(--site-theme-picker-collapsed)]',
                        pillChrome,
                    )}
                >
                    {themes.map((option) => {
                        const selected = option.slug === active;

                        return (
                            <button
                                key={option.slug}
                                type="button"
                                aria-label={option.name}
                                aria-pressed={selected}
                                title={option.name}
                                onClick={() => {
                                    onSelect(option.slug);
                                    close(true);
                                }}
                                className={cn(
                                    'group inline-flex size-6 cursor-pointer items-center justify-center rounded-full transition-colors duration-fast hover:bg-accent/70',
                                    focusRing,
                                )}
                            >
                                <ThemeDot
                                    swatch={option.swatch}
                                    selected={selected}
                                />
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
