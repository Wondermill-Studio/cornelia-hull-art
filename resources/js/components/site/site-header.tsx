import { Menu } from 'lucide-react';
import { useRef } from 'react';
import type { MouseEvent } from 'react';
import {
    focusRing,
    SiteLink,
    useIsCurrentPath,
} from '@/components/site/site-link';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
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
     * wordmark navigates to `homeHref` as usual.
     */
    onBrandClickAtHome?: () => void;
    className?: string;
};

/**
 * Wordmark and main navigation. From the md breakpoint the links sit in
 * the header; below it they move into a sheet behind a menu button.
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
    // Set when the menu closes because a link in it was followed. Focus then
    // stays with the link's destination instead of jumping back to the menu
    // button, which would scroll an in-page target (#about) out of view.
    const followedLink = useRef(false);

    const handleBrandClick = (event: MouseEvent<Element>) => {
        if (
            !onHome ||
            !onBrandClickAtHome ||
            event.metaKey ||
            event.ctrlKey ||
            event.shiftKey ||
            event.altKey ||
            event.button !== 0
        ) {
            return;
        }

        event.preventDefault();
        onBrandClickAtHome();
    };

    return (
        <header
            className={cn(
                'z-20 px-5 py-4 sm:px-10 lg:px-20 lg:py-7',
                variant === 'overlay'
                    ? 'absolute inset-x-0 top-0 bg-header bg-header-fade backdrop-blur-header text-shadow-scenery'
                    : 'relative border-b border-border bg-background',
                className,
            )}
        >
            <div className="mx-auto flex w-full max-w-[104rem] items-center justify-between gap-6">
                <SiteLink
                    href={homeHref}
                    onClick={handleBrandClick}
                    title={
                        onHome && onBrandClickAtHome
                            ? 'Switch theme'
                            : undefined
                    }
                    className={cn(
                        'font-heading text-2xl leading-none text-foreground sm:text-[1.625rem]',
                        focusRing,
                    )}
                >
                    {siteName}
                </SiteLink>

                <nav aria-label="Main" className="hidden md:block">
                    <ul className="flex gap-7">
                        {links.map((link) => (
                            <li key={link.href + link.label}>
                                <SiteLink
                                    href={link.href}
                                    aria-current={
                                        isCurrent(link) ? 'page' : undefined
                                    }
                                    className={cn(
                                        'block border-b border-transparent py-1.5 text-base text-foreground underline-offset-4',
                                        isCurrent(link)
                                            ? 'border-foreground font-bold'
                                            : 'hover:underline',
                                        focusRing,
                                    )}
                                >
                                    {link.label}
                                </SiteLink>
                            </li>
                        ))}
                    </ul>
                </nav>

                <Sheet>
                    <SheetTrigger asChild>
                        <button
                            type="button"
                            className={cn(
                                '-mr-2.5 grid size-11 cursor-pointer place-items-center text-foreground md:hidden',
                                focusRing,
                            )}
                        >
                            <Menu aria-hidden="true" className="size-6" />
                            <span className="sr-only">Open menu</span>
                        </button>
                    </SheetTrigger>
                    <SheetContent
                        side="right"
                        aria-describedby={undefined}
                        onCloseAutoFocus={(event) => {
                            if (followedLink.current) {
                                followedLink.current = false;
                                event.preventDefault();
                            }
                        }}
                        className="bg-background px-6 pt-16 pb-8 font-body text-foreground"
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
                                                    'block py-3 font-heading text-h3 underline-offset-8',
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
                    </SheetContent>
                </Sheet>
            </div>
        </header>
    );
}
