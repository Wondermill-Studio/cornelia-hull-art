import { Menu, ShoppingBag, X } from 'lucide-react';
import { useRef } from 'react';
import {
    focusRing,
    SiteLink,
    useIsCurrentPath,
} from '@/components/site/site-link';
import { navRowFrom, SiteNav } from '@/components/site/site-nav';
import type { NavRowFrom } from '@/components/site/site-nav';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useHomeLogoCooldown } from '@/lib/site-theme';
import { cn } from '@/lib/utils';
import type { SiteNavLink } from '@/types';

type SiteHeaderProps = {
    /** The wordmark; links to `homeHref`. */
    siteName: string;
    homeHref?: string;
    links: SiteNavLink[];
    /**
     * `overlay` (default): lies over the scenery hero at the top of the page,
     * filled with the theme's header token (often transparent). `solid`: an
     * ordinary bar on the page background, for pages without a hero.
     */
    variant?: 'overlay' | 'solid';
    /**
     * Called when the visitor clicks the wordmark while already on `homeHref`
     * (e.g. to cycle through site themes). From any other page, clicking the
     * wordmark always navigates to `homeHref`.
     */
    onBrandClickAtHome?: () => void;
    className?: string;
};

/**
 * The row of links and what stands in for it, by the breakpoint the row
 * shows from. Whole class names, so that the stylesheet has them.
 */
const arrangement: Record<NavRowFrom, { row: string; narrow: string }> = {
    md: { row: 'hidden md:block', narrow: 'md:hidden' },
    lg: { row: 'hidden lg:block', narrow: 'lg:hidden' },
    xl: { row: 'hidden xl:block', narrow: 'xl:hidden' },
    '2xl': { row: 'hidden 2xl:block', narrow: '2xl:hidden' },
};

/**
 * Wordmark and main navigation. Where every link fits on one line beside
 * the signature the links sit in the header; in a narrower window they
 * move into a sheet behind a menu button (`navRowFrom`), so the row never
 * wraps. While the cart holds something, the narrow header also has the
 * cart itself, as a bag with the number of things in it, beside the menu
 * button; with an empty cart there is no sign of it, as in the row.
 */
export function SiteHeader({
    siteName,
    homeHref = '/',
    links,
    variant = 'overlay',
    onBrandClickAtHome,
    className,
}: SiteHeaderProps) {
    const isCurrentPath = useIsCurrentPath();
    const isCurrent = (link: SiteNavLink) =>
        link.current ?? isCurrentPath(link.href);
    const onHome = isCurrentPath(homeHref);
    const themeCooldown = useHomeLogoCooldown();
    const isHomeThemeSwitcher = onHome && Boolean(onBrandClickAtHome);
    const brandDisabled = isHomeThemeSwitcher && themeCooldown;
    // Set when the menu closes because a link in it was followed. Focus then
    // stays with the link's destination instead of jumping back to the menu
    // button, which would scroll an in-page target (#about) out of view.
    const { row, narrow } = arrangement[navRowFrom(links)];
    const cart = links.find((link) => link.count !== undefined);
    const followedLink = useRef(false);
    // How the menu was opened. Radix gives focus to the first control in an
    // opening dialog that is not a link: here, the close button. Opened by
    // a press or a tap, focus goes to the menu itself instead (still inside
    // the dialog, which keeps it there), so no control looks chosen;
    // opened from the keyboard it goes to the close button as before.
    const openedByPointer = useRef(false);
    const menuRef = useRef<HTMLDivElement>(null);

    // `select-none` here and on the links: a quick double press or a drag
    // across the navigation does not leave words highlighted. They stay
    // links and buttons, focusable and named as before.
    const brandClass =
        'inline-flex shrink-0 items-center text-foreground select-none';
    const brandMark = (
        <>
            <span
                aria-hidden="true"
                className={cn(
                    'site-brand-signature-wrap',
                    variant === 'overlay' &&
                        'site-brand-signature-wrap--scenery',
                )}
            >
                <span
                    data-brand-signature=""
                    className="site-brand-signature h-[2.375rem] sm:h-12 lg:h-[3.25rem]"
                />
            </span>
            <span className="sr-only">{siteName}</span>
        </>
    );

    return (
        <header
            className={cn(
                'z-20 px-5 sm:px-10 lg:px-20',
                variant === 'overlay'
                    ? 'absolute inset-x-0 top-0 bg-header bg-header-fade py-3 backdrop-blur-header text-shadow-scenery sm:py-4 lg:py-5'
                    : 'relative border-b border-border bg-background py-3 sm:py-3.5 lg:py-4',
                className,
            )}
        >
            <div className="mx-auto flex w-full max-w-[104rem] items-center justify-between gap-6">
                {isHomeThemeSwitcher ? (
                    <button
                        type="button"
                        data-brand-switcher=""
                        disabled={brandDisabled}
                        onClick={onBrandClickAtHome}
                        aria-label={
                            brandDisabled
                                ? siteName
                                : `${siteName}. Change theme`
                        }
                        title={brandDisabled ? undefined : 'Change theme'}
                        className={cn(
                            brandClass,
                            brandDisabled ? 'cursor-default' : 'cursor-pointer',
                            focusRing,
                        )}
                    >
                        {brandMark}
                    </button>
                ) : (
                    <SiteLink
                        href={homeHref}
                        className={cn('cursor-pointer', brandClass, focusRing)}
                    >
                        {brandMark}
                    </SiteLink>
                )}

                <SiteNav links={links} isCurrent={isCurrent} className={row} />

                <div className={cn('-mr-2.5 flex items-center gap-1', narrow)}>
                    {cart && (
                        <SiteLink
                            href={cart.href}
                            data-header-cart=""
                            aria-label={`Cart, ${cart.count} ${cart.count === 1 ? 'item' : 'items'}`}
                            aria-current={isCurrent(cart) ? 'page' : undefined}
                            className={cn(
                                'flex h-11 min-w-11 cursor-pointer items-center justify-center gap-1.5 px-2 text-base text-foreground select-none',
                                isCurrent(cart) && 'font-semibold',
                                focusRing,
                            )}
                        >
                            <ShoppingBag
                                aria-hidden="true"
                                className="size-[1.375rem]"
                                strokeWidth={1.75}
                            />
                            <span aria-hidden="true" className="tabular-nums">
                                {cart.count}
                            </span>
                        </SiteLink>
                    )}
                    <Sheet>
                        <SheetTrigger asChild>
                            <button
                                type="button"
                                onClick={(event) => {
                                    // A click made by Enter or Space counts
                                    // no presses of a pointer.
                                    openedByPointer.current = event.detail > 0;
                                }}
                                className={cn(
                                    'grid size-11 cursor-pointer place-items-center text-foreground',
                                    focusRing,
                                )}
                            >
                                <Menu aria-hidden="true" className="size-6" />
                                <span className="sr-only">Open menu</span>
                            </button>
                        </SheetTrigger>
                        <SheetContent
                            ref={menuRef}
                            side="right"
                            showCloseButton={false}
                            aria-describedby={undefined}
                            onOpenAutoFocus={(event) => {
                                if (openedByPointer.current) {
                                    openedByPointer.current = false;
                                    event.preventDefault();
                                    menuRef.current?.focus({
                                        preventScroll: true,
                                    });
                                }
                            }}
                            onCloseAutoFocus={(event) => {
                                if (followedLink.current) {
                                    followedLink.current = false;
                                    event.preventDefault();
                                }
                            }}
                            className="bg-background px-6 pt-16 pb-8 font-body text-foreground outline-none"
                        >
                            <SheetTitle className="sr-only">Menu</SheetTitle>
                            <nav aria-label="Main">
                                <ul className="flex flex-col">
                                    {links.map((link) => (
                                        <li key={link.href + link.label}>
                                            <SheetClose asChild>
                                                <SiteLink
                                                    href={link.href}
                                                    onClick={() => {
                                                        followedLink.current = true;
                                                    }}
                                                    aria-current={
                                                        isCurrent(link)
                                                            ? 'page'
                                                            : undefined
                                                    }
                                                    className={cn(
                                                        'block py-3 font-heading text-h3 underline-offset-8 select-none',
                                                        isCurrent(link)
                                                            ? 'underline decoration-1'
                                                            : 'hover:underline',
                                                        focusRing,
                                                    )}
                                                >
                                                    {link.label}
                                                </SiteLink>
                                            </SheetClose>
                                        </li>
                                    ))}
                                </ul>
                            </nav>
                            {/*
                          The menu's own close button, in place of the
                          sheet's: round, and ringed only for keyboard
                          focus (`focus-visible`), where the sheet's draws
                          a square ring on any focus, a press included.
                        */}
                            <SheetClose asChild>
                                <button
                                    type="button"
                                    className="absolute top-1 right-1 grid size-10 cursor-pointer place-items-center rounded-full text-foreground opacity-70 -outline-offset-2 transition-opacity hover:opacity-100 focus-visible:opacity-100 focus-visible:outline-2 focus-visible:outline-ring"
                                >
                                    <X aria-hidden="true" className="size-4" />
                                    <span className="sr-only">Close</span>
                                </button>
                            </SheetClose>
                        </SheetContent>
                    </Sheet>
                </div>
            </div>
        </header>
    );
}
