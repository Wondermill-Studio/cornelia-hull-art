import { Link } from '@inertiajs/react';
import type { ComponentProps, MouseEvent } from 'react';
import { cn } from '@/lib/utils';
import { useOwnPage } from '@/motion';

/** Keyboard focus ring for links and controls on the public site. */
export const focusRing =
    'outline-offset-4 focus-visible:outline-2 focus-visible:outline-ring';

// Anchor props, less the handlers Inertia's Link gives another meaning
// (visit events) or a looser element type.
type SiteLinkProps = Omit<
    ComponentProps<'a'>,
    'href' | 'onClick' | 'onProgress' | 'onError' | 'onCancel'
> & {
    href: string;
    onClick?: (event: MouseEvent<Element>) => void;
    /**
     * Render a plain anchor even for a same-site path, so following it is a
     * full page load (e.g. a development `?theme=` preview).
     */
    native?: boolean;
};

/** Whether a link stays on this site and can be an Inertia visit. */
function isSitePath(href: string): boolean {
    return href.startsWith('/') && !href.startsWith('//');
}

/**
 * A link that is an Inertia visit for paths on this site and a plain anchor
 * for anything else (other sites, `#anchors`, `mailto:`).
 */
export function SiteLink({ href, native = false, ...props }: SiteLinkProps) {
    if (native || !isSitePath(href)) {
        return <a href={href} {...props} />;
    }

    return <Link href={href} {...props} />;
}

/** The path part of a URL or href, without query string or hash. */
function pathOf(url: string): string {
    return url.split(/[?#]/)[0] || '/';
}

/**
 * Whether an href points at the current page, comparing paths only. Hash
 * links and other sites are never current. In a page that is being left,
 * "current" stays that page (useOwnPage).
 */
export function useIsCurrentPath(): (href: string) => boolean {
    const { url } = useOwnPage();

    return (href) => isSitePath(href) && pathOf(href) === pathOf(url);
}

type MoreLinkProps = ComponentProps<typeof SiteLink> & {
    /** Hide the trailing arrow. */
    plain?: boolean;
};

/** A text link in the link colour, e.g. "View the painting →". */
export function MoreLink({
    className,
    children,
    plain = false,
    ...props
}: MoreLinkProps) {
    return (
        <SiteLink
            className={cn(
                'w-fit text-base font-semibold text-link underline-offset-4 hover:underline',
                focusRing,
                className,
            )}
            {...props}
        >
            {children}
            {!plain && <span aria-hidden="true"> →</span>}
        </SiteLink>
    );
}
