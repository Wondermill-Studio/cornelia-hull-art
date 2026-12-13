import { Link, router, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    CircleUserRound,
    FileText,
    Globe,
    Hammer,
    History,
    House,
    LogOut,
    Mail,
    MessageSquareQuote,
    Package,
    Palette,
    SlidersHorizontal,
    Users,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import { edit as account } from '@/routes/profile';
import { activity, home, people, siteSettings } from '@/routes/studio';
import { index as artworkIndex } from '@/routes/studio/artwork';
import { index as inquiriesIndex } from '@/routes/studio/inquiries';
import { index as ordersIndex } from '@/routes/studio/orders';
import { index as pagesIndex } from '@/routes/studio/pages';
import { index as requestsIndex } from '@/routes/studio/requests';
import { index as seriesIndex } from '@/routes/studio/series';
import type { StudioPermissions } from '@/types';

type NavLink = {
    label: string;
    href: string;
    icon: LucideIcon;
    /** The permission it needs. The server enforces it; this only hides the link. */
    permission: keyof StudioPermissions;
    /** Also current on addresses below this one (e.g. /studio/artwork/12). */
    section?: string;
};

/**
 * The studio menu (plan section 8), in its groups. A person sees only the
 * links their role allows.
 */
const groups: NavLink[][] = [
    [
        {
            label: 'Home',
            href: home().url,
            icon: House,
            permission: 'useStudio',
        },
        {
            label: 'Artwork',
            href: artworkIndex().url,
            icon: Palette,
            permission: 'manageArtwork',
            section: '/studio/artwork',
        },
        {
            label: 'Made to order',
            href: seriesIndex().url,
            icon: Hammer,
            permission: 'manageArtwork',
            section: '/studio/made-to-order',
        },
        {
            label: 'Pages',
            href: pagesIndex().url,
            icon: FileText,
            permission: 'managePages',
            section: '/studio/pages',
        },
        {
            label: 'Messages',
            href: inquiriesIndex().url,
            icon: Mail,
            permission: 'manageInquiries',
            section: '/studio/messages',
        },
        {
            label: 'Orders',
            href: ordersIndex().url,
            icon: Package,
            permission: 'manageOrders',
            section: '/studio/orders',
        },
        {
            label: 'Requests',
            href: requestsIndex().url,
            icon: MessageSquareQuote,
            permission: 'manageOrders',
            section: '/studio/requests',
        },
    ],
    [
        {
            label: 'Site settings',
            href: siteSettings().url,
            icon: SlidersHorizontal,
            permission: 'manageSiteSettings',
            section: '/studio/site-settings',
        },
        {
            label: 'People',
            href: people().url,
            icon: Users,
            permission: 'managePeople',
            section: '/studio/people',
        },
        {
            label: 'Activity',
            href: activity().url,
            icon: History,
            permission: 'viewActivity',
            section: '/studio/activity',
        },
    ],
];

const myAccount: NavLink = {
    label: 'My account',
    href: account().url,
    icon: CircleUserRound,
    permission: 'useStudio',
    section: '/studio/account',
};

function isCurrent(link: NavLink, path: string): boolean {
    return (
        path === link.href ||
        (link.section !== undefined &&
            (path === link.section || path.startsWith(`${link.section}/`)))
    );
}

/**
 * `full`: icon and words side by side (laptop sidebar, phone menu).
 * `responsive`: on a tablet (`md`) a narrow rail with the words under the
 * icon; from `lg` the full form.
 */
export type StudioNavLayout = 'full' | 'responsive';

function itemClass(layout: StudioNavLayout, current: boolean): string {
    return cn(
        'relative flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left text-base font-medium text-foreground outline-none',
        // A short window (an ordinary laptop): slightly closer rows, so
        // the whole menu is in view at 1366 by 768 (`studio-short`,
        // app.css).
        'studio-short:min-h-10 studio-short:py-2',
        'hover:bg-sidebar-accent focus-visible:ring-[3px] focus-visible:ring-ring',
        layout === 'responsive' &&
            'max-lg:flex-col max-lg:gap-1 max-lg:px-1 max-lg:py-2 max-lg:text-center max-lg:text-sm max-lg:leading-tight',
        current &&
            'bg-sidebar-accent font-semibold before:absolute before:inset-y-2 before:left-0 before:w-1 before:rounded-full before:bg-foreground',
    );
}

function Item({
    link,
    layout,
    path,
}: {
    link: NavLink;
    layout: StudioNavLayout;
    path: string;
}) {
    const current = isCurrent(link, path);

    return (
        <li>
            <Link
                href={link.href}
                aria-current={current ? 'page' : undefined}
                className={itemClass(layout, current)}
            >
                <link.icon aria-hidden="true" className="size-6 shrink-0" />
                <span>{link.label}</span>
            </Link>
        </li>
    );
}

function Group({
    children,
    divided = false,
    className,
}: {
    children: ReactNode;
    /** A line above, separating it from the group before. */
    divided?: boolean;
    className?: string;
}) {
    return (
        <ul
            className={cn(
                'flex flex-col gap-1 studio-short:gap-0.5',
                divided &&
                    'mt-3 border-t border-border pt-3 studio-short:mt-1 studio-short:pt-1',
                className,
            )}
        >
            {children}
        </ul>
    );
}

/**
 * The studio menu with the signed-in person's name and role. Used by
 * StudioLayout in the sidebar (laptop), the rail (tablet) and the menu
 * sheet (phone).
 */
export function StudioNav({ layout }: { layout: StudioNavLayout }) {
    const page = usePage();
    const { auth } = page.props;
    const path = new URL(page.url, 'http://localhost').pathname;
    // The sidebar and the rail keep their foot in view (her account, the
    // site, signing out) however short the window.
    const pinned = layout === 'responsive';
    const visibleGroups = groups
        .map((group) =>
            group.filter((link) => auth.permissions[link.permission]),
        )
        .filter((group) => group.length > 0);

    return (
        <nav
            aria-label="Studio"
            className={cn('flex flex-1 flex-col', pinned && 'min-h-0')}
        >
            {/* In the sidebar the menu scrolls by itself when the window
                is too short for it, and the foot below stays where it is.
                The padding keeps a focus ring from being cut by the
                scrolling edge. The phone's menu scrolls as one sheet. */}
            <div
                className={cn(
                    pinned && '-m-1 min-h-0 flex-1 overflow-y-auto p-1',
                )}
            >
                {visibleGroups.map((group, index) => (
                    <Group key={group[0].href} divided={index > 0}>
                        {group.map((link) => (
                            <Item
                                key={link.href}
                                link={link}
                                layout={layout}
                                path={path}
                            />
                        ))}
                    </Group>
                ))}
            </div>

            <div
                className={cn(
                    'pt-6 studio-short:pt-1',
                    pinned ? 'shrink-0' : 'mt-auto',
                )}
            >
                <div
                    data-test="signed-in-person"
                    className={cn(
                        'border-t border-border px-3 pt-4 pb-2',
                        // In a short window, name and role on one line where
                        // they fit; a long name with a long role takes two,
                        // and the spacing around is close enough that the
                        // whole menu still shows at 1366 by 768.
                        'studio-short:flex studio-short:flex-wrap studio-short:items-baseline studio-short:gap-x-2 studio-short:pt-2 studio-short:pb-1',
                        layout === 'responsive' && 'max-lg:hidden',
                    )}
                >
                    <p className="text-base font-semibold break-words">
                        {auth.user.name}
                    </p>
                    {auth.roleLabel && (
                        <p className="text-base text-muted-foreground">
                            {auth.roleLabel}
                        </p>
                    )}
                </div>
                {/* In the rail the person's name is hidden (the top bar shows
                    it), so a line takes its place. */}
                <Group
                    className={cn(
                        layout === 'responsive' &&
                            'max-lg:border-t max-lg:border-border max-lg:pt-3',
                    )}
                >
                    <Item link={myAccount} layout={layout} path={path} />
                    <li>
                        {/* The public site, in a tab of its own, as an editor's
                            "View on site" opens: her place in the studio stays. */}
                        <a
                            href="/"
                            target="_blank"
                            rel="noopener"
                            aria-label="View the site (opens in a new tab)"
                            className={itemClass(layout, false)}
                        >
                            <Globe
                                aria-hidden="true"
                                className="size-6 shrink-0"
                            />
                            <span>View the site</span>
                        </a>
                    </li>
                    <li>
                        <Link
                            href={logout()}
                            as="button"
                            onClick={() => router.flushAll()}
                            className={itemClass(layout, false)}
                            data-test="logout-button"
                        >
                            <LogOut
                                aria-hidden="true"
                                className="size-6 shrink-0"
                            />
                            <span>Sign out</span>
                        </Link>
                    </li>
                </Group>
            </div>
        </nav>
    );
}
