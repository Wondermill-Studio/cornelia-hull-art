import { focusRing, SiteLink } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { PublicLink } from '@/types';

type BreadcrumbProps = {
    /** The pages above this one, nearest last. */
    crumbs: PublicLink[];
    /** This page, as the last word: not a link. */
    current: string;
    /**
     * Inside a page's own column, above its heading: the links and the last
     * word stay in the quiet colour of the line. Without it (a line of its
     * own at the top of a page) the links are in the link colour and the
     * last word in the text's.
     */
    quiet?: boolean;
    /** Where the line sits: the page's measure and padding, say. */
    className?: string;
};

/** The way back up from a page: "Gallery / Stones / This piece". */
export function Breadcrumb({
    crumbs,
    current,
    quiet = false,
    className,
}: BreadcrumbProps) {
    return (
        <nav
            aria-label="Breadcrumb"
            className={cn('text-small text-muted-foreground', className)}
        >
            <ol className="flex flex-wrap items-center gap-x-2 gap-y-1">
                {crumbs.map((crumb) => (
                    <li key={crumb.href} className="flex items-center gap-2">
                        <SiteLink
                            href={crumb.href}
                            className={cn(
                                !quiet && 'text-link',
                                'underline-offset-4 hover:underline',
                                focusRing,
                            )}
                        >
                            {crumb.label}
                        </SiteLink>
                        <span aria-hidden="true">/</span>
                    </li>
                ))}
                <li
                    aria-current="page"
                    className={quiet ? undefined : 'text-foreground'}
                >
                    {current}
                </li>
            </ol>
        </nav>
    );
}
