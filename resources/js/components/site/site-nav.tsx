import { useEffect, useId, useRef, useState } from 'react';
import type { FocusEvent } from 'react';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { useActiveSiteTheme } from '@/lib/site-theme';
import { cn } from '@/lib/utils';
import { useOwnPage } from '@/motion';
import type { SiteNavLink } from '@/types';

type Box = {
    left: number;
    width: number;
};

type ActiveAura = {
    box: Box | null;
    glide: boolean;
    /** Incremented only when navigation moves the active indicator to a new link. */
    bloomKey: number;
};

type SpringState = {
    x: number;
    vx: number;
    w: number;
    vw: number;
    targetX: number;
    targetW: number;
    visible: boolean;
    rafId: number | null;
    lastTime: number;
};

type SiteNavProps = {
    links: SiteNavLink[];
    isCurrent: (link: SiteNavLink) => boolean;
    /** Shows the row from its breakpoint up (`navRowFrom`), e.g. `hidden lg:block`. */
    className?: string;
};

/** The breakpoints a header can show its row of links from. */
export type NavRowFrom = 'md' | 'lg' | 'xl' | '2xl';

/*
 * How wide the row of links is taken to be, without measuring it: so much
 * for each letter and each gap, in pixels of the navigation's type, a
 * little more than the widest of the five themes sets them (measured:
 * tests/Browser/site-navigation.spec.ts holds the row to it). The cart's
 * link is counted whether or not the cart holds anything, so that the
 * header does not change its arrangement when the first thing is added.
 */
const LETTER = 9;
const GAP = 28;
const CART = 'Cart (9)';

/** The room a header has for the row at each breakpoint, beside the signature. */
const ROOM: [NavRowFrom, number][] = [
    ['md', 558],
    ['lg', 726],
    ['xl', 982],
];

/**
 * The narrowest breakpoint at which every link fits on one line beside
 * the signature. Below it the links are in the menu (SiteHeader): the
 * row never wraps and never runs off the header.
 */
export function navRowFrom(links: SiteNavLink[]): NavRowFrom {
    const labels = links
        .filter((link) => link.count === undefined)
        .map((link) => link.label)
        .concat(CART);
    const row =
        labels.reduce((sum, label) => sum + label.length * LETTER, 0) +
        (labels.length - 1) * GAP;

    return ROOM.find(([, room]) => row <= room)?.[0] ?? '2xl';
}

const AURA_PAD_X = 20;
const RAIL_PAD_X = 3;
// The rail's own spring: softer than the motion tokens' default (260 and
// 30), and worked out by hand each frame (below), so that the rail keeps
// its speed as it flows from link to link. One of the navigation's own
// timings, a recorded exception to "a timing comes from a token"
// (docs/motion.md, "The navigation's own timings").
const SPRING_STIFFNESS = 220;
const SPRING_DAMPING = 24;

/**
 * Desktop main navigation:
 * - Active page: feathered ambient radial glow that fades from the previous
 *   link, glides to the newly selected link, and briefly blooms on arrival.
 * - Hover & keyboard focus: a textured, softly fuzzy charcoal-drawn underline
 *   driven by a velocity-preserving spring so it flows effortlessly from item
 *   to item. Keyboard focus shows the same rail and, for the keyboard only
 *   (`:focus-visible`), the site's ordinary focus ring round the link.
 *
 * All colours come from theme tokens (resources/css/app.css) and every motion
 * respects prefers-reduced-motion automatically.
 */
export function SiteNav({ links, isCurrent, className }: SiteNavProps) {
    const { theme } = useOwnPage().props;
    const activeTheme = useActiveSiteTheme(theme);
    const activeIndex = links.findIndex((link) => isCurrent(link));
    const charcoalFilterId = `site-nav-charcoal-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`;

    const containerRef = useRef<HTMLDivElement>(null);
    const railRef = useRef<HTMLSpanElement>(null);
    const itemRefs = useRef<(HTMLLIElement | null)[]>([]);
    const previousActiveRef = useRef<number | undefined>(undefined);
    const focusedIndexRef = useRef<number | null>(null);
    const springRef = useRef<SpringState>({
        x: 0,
        vx: 0,
        w: 0,
        vw: 0,
        targetX: 0,
        targetW: 0,
        visible: false,
        rafId: null,
        lastTime: 0,
    });

    const [activeAura, setActiveAura] = useState<ActiveAura>({
        box: null,
        glide: false,
        bloomKey: 0,
    });
    const [railVisible, setRailVisible] = useState(false);

    const measureItem = (index: number): Box | null => {
        if (index < 0) {
            return null;
        }

        const item = itemRefs.current[index];

        if (!item) {
            return null;
        }

        return {
            left: item.offsetLeft,
            width: item.offsetWidth,
        };
    };

    const applyRailGeometry = (x: number, w: number) => {
        const rail = railRef.current;

        if (!rail) {
            return;
        }

        rail.style.transform = `translate3d(${x.toFixed(2)}px, 0, 0)`;
        rail.style.width = `${Math.max(0, w).toFixed(2)}px`;
    };

    const stopSpring = () => {
        const state = springRef.current;

        if (state.rafId !== null) {
            window.cancelAnimationFrame(state.rafId);
            state.rafId = null;
        }
    };

    const moveRailTo = (index: number) => {
        const box = measureItem(index);

        if (!box) {
            return;
        }

        const targetX = box.left - RAIL_PAD_X;
        const targetW = box.width + RAIL_PAD_X * 2;
        const state = springRef.current;
        const reduced =
            typeof window !== 'undefined' &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        // First entry (or reduced motion): place directly under the target item
        // with zero fly-in from x=0, then spring smoothly between subsequent items.
        if (!state.visible || reduced) {
            stopSpring();
            state.x = targetX;
            state.w = targetW;
            state.vx = 0;
            state.vw = 0;
            state.targetX = targetX;
            state.targetW = targetW;
            state.visible = true;
            applyRailGeometry(targetX, targetW);
            setRailVisible(true);

            return;
        }

        state.targetX = targetX;
        state.targetW = targetW;
        state.visible = true;
        setRailVisible(true);

        if (state.rafId !== null) {
            return;
        }

        state.lastTime = performance.now();

        const step = (now: number) => {
            const rawDt = Math.min((now - state.lastTime) / 1000, 0.032);
            state.lastTime = now;

            // Substep for identical feel across 60Hz–240Hz displays.
            const substeps = rawDt > 0.016 ? 2 : 1;
            const dt = rawDt / substeps;

            for (let i = 0; i < substeps; i++) {
                const ax =
                    SPRING_STIFFNESS * (state.targetX - state.x) -
                    SPRING_DAMPING * state.vx;
                state.vx += ax * dt;
                state.x += state.vx * dt;

                const aw =
                    SPRING_STIFFNESS * (state.targetW - state.w) -
                    SPRING_DAMPING * state.vw;
                state.vw += aw * dt;
                state.w += state.vw * dt;
            }

            const settled =
                Math.abs(state.targetX - state.x) < 0.2 &&
                Math.abs(state.vx) < 0.5 &&
                Math.abs(state.targetW - state.w) < 0.2 &&
                Math.abs(state.vw) < 0.5;

            if (settled) {
                state.x = state.targetX;
                state.w = state.targetW;
                state.vx = 0;
                state.vw = 0;
                state.rafId = null;
                applyRailGeometry(state.x, state.w);

                return;
            }

            applyRailGeometry(state.x, state.w);
            state.rafId = window.requestAnimationFrame(step);
        };

        state.rafId = window.requestAnimationFrame(step);
    };

    const hideRail = () => {
        springRef.current.visible = false;
        setRailVisible(false);
    };

    useEffect(() => {
        return () => {
            const state = springRef.current;

            if (state.rafId !== null) {
                window.cancelAnimationFrame(state.rafId);
                state.rafId = null;
            }
        };
    }, []);

    useEffect(() => {
        const container = containerRef.current;

        if (!container) {
            return;
        }

        const sync = (isResize: boolean) => {
            const box = measureItem(activeIndex);
            const previous = previousActiveRef.current;
            const changed =
                !isResize && previous !== undefined && previous !== activeIndex;

            if (!isResize) {
                previousActiveRef.current = activeIndex;
            }

            setActiveAura((current) => ({
                box: box
                    ? {
                          left: box.left - AURA_PAD_X,
                          width: box.width + AURA_PAD_X * 2,
                      }
                    : null,
                glide:
                    changed &&
                    previous !== undefined &&
                    previous >= 0 &&
                    box !== null,
                bloomKey:
                    changed && box !== null
                        ? current.bloomKey + 1
                        : current.bloomKey,
            }));
        };

        const frame = window.requestAnimationFrame(() => sync(false));
        const observer =
            typeof ResizeObserver !== 'undefined'
                ? new ResizeObserver(() => sync(true))
                : null;

        observer?.observe(container);

        let cancelled = false;

        if ('fonts' in document) {
            void document.fonts.ready.then(() => {
                if (!cancelled) {
                    sync(true);
                }
            });
        }

        return () => {
            cancelled = true;
            window.cancelAnimationFrame(frame);
            observer?.disconnect();
        };
    }, [activeIndex, links.length, activeTheme.slug]);

    const handlePointerLeave = () => {
        if (focusedIndexRef.current !== null) {
            moveRailTo(focusedIndexRef.current);

            return;
        }

        hideRail();
    };

    const handleBlur = (event: FocusEvent<HTMLDivElement>) => {
        if (
            !containerRef.current?.contains(event.relatedTarget as Node | null)
        ) {
            focusedIndexRef.current = null;
            hideRail();
        }
    };

    return (
        <nav aria-label="Main" className={className}>
            <div
                ref={containerRef}
                onPointerLeave={handlePointerLeave}
                onBlur={handleBlur}
                className="relative"
            >
                <span
                    aria-hidden="true"
                    data-nav-active-aura=""
                    data-nav-bloom={activeAura.bloomKey}
                    className={cn(
                        'site-nav__active-aura',
                        activeAura.box ? 'opacity-100' : 'opacity-0',
                        activeAura.glide && 'site-nav__active-aura--glide',
                    )}
                    style={
                        activeAura.box
                            ? {
                                  transform: `translate3d(${activeAura.box.left}px, 0, 0)`,
                                  width: `${activeAura.box.width}px`,
                              }
                            : undefined
                    }
                >
                    {activeAura.bloomKey > 0 && (
                        <span
                            key={activeAura.bloomKey}
                            className="site-nav__bloom-pulse"
                        />
                    )}
                </span>

                <span
                    ref={railRef}
                    aria-hidden="true"
                    data-nav-hover-rail=""
                    data-visible={railVisible ? 'true' : 'false'}
                    className={cn(
                        'site-nav__hover-rail',
                        railVisible
                            ? 'site-nav__hover-rail--visible'
                            : 'site-nav__hover-rail--hidden',
                    )}
                >
                    <svg
                        viewBox="0 0 120 14"
                        preserveAspectRatio="none"
                        className="site-nav__charcoal-svg"
                    >
                        <defs>
                            <filter
                                id={charcoalFilterId}
                                x="-6%"
                                y="-60%"
                                width="112%"
                                height="220%"
                            >
                                <feTurbulence
                                    type="fractalNoise"
                                    baseFrequency="0.14 0.55"
                                    numOctaves="3"
                                    seed="7"
                                    result="grain"
                                />
                                <feDisplacementMap
                                    in="SourceGraphic"
                                    in2="grain"
                                    scale="2.8"
                                    xChannelSelector="R"
                                    yChannelSelector="G"
                                />
                            </filter>
                        </defs>
                        {/* Soft powdery charcoal smudge halo */}
                        <path
                            d="M 4 7.2 C 34 5.8, 84 8.0, 116 6.8"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="5.4"
                            strokeLinecap="round"
                            className="site-nav__charcoal-smudge"
                        />
                        {/* Textured hand-drawn charcoal core */}
                        <path
                            d="M 3 7.1 C 32 5.7, 86 7.9, 117 6.7"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="3.3"
                            strokeLinecap="round"
                            filter={`url(#${charcoalFilterId})`}
                            className="site-nav__charcoal-core"
                        />
                        {/* Dry-paper tooth highlight pass */}
                        <path
                            d="M 7 7.8 C 40 6.8, 80 7.9, 113 7.0"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="1.8"
                            strokeLinecap="round"
                            strokeDasharray="16 4 9 3 22 5"
                            filter={`url(#${charcoalFilterId})`}
                            className="site-nav__charcoal-tooth"
                        />
                    </svg>
                </span>

                <ul className="relative z-10 flex items-center gap-7">
                    {links.map((link, index) => {
                        const current = index === activeIndex;

                        return (
                            <li
                                key={link.href + link.label}
                                ref={(element) => {
                                    itemRefs.current[index] = element;
                                }}
                                className="relative"
                            >
                                <SiteLink
                                    href={link.href}
                                    aria-current={current ? 'page' : undefined}
                                    onPointerEnter={() => moveRailTo(index)}
                                    onFocus={() => {
                                        focusedIndexRef.current = index;
                                        moveRailTo(index);
                                    }}
                                    className={cn(
                                        // Keyboard focus shows the rail,
                                        // as a pointer over the link
                                        // does, and the site's ring too.
                                        'site-nav__link relative block py-1.5 text-base whitespace-nowrap text-foreground select-none',
                                        focusRing,
                                        current &&
                                            'site-nav__link--current font-semibold',
                                        current &&
                                            activeAura.bloomKey > 0 &&
                                            'site-nav__link--arrived',
                                    )}
                                >
                                    {link.label}
                                </SiteLink>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </nav>
    );
}
