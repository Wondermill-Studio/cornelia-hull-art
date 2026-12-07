import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import SiteLayout from '@/layouts/site-layout';
import ThemedLayout from '@/layouts/themed-layout';
import { PageTransition } from '@/motion';
import type { PageTransitionConfig, SceneRest } from '@/motion';
import type { PublicPageProps } from '@/types';

/** What a public page says about itself to the layout around it. */
export type PublicPageConfig = {
    /** `overlay` when the page opens with scenery; otherwise `solid`. */
    header?: 'overlay' | 'solid';
    /**
     * How the page arrives and leaves (docs/motion.md). The default
     * preset when left out.
     */
    transition?: PageTransitionConfig;
    /**
     * For a page that opens with the theme's scenery in a `PageScenery`:
     * where that scenery rests. `{}` is as drawn.
     */
    scenery?: SceneRest;
};

type PublicLayoutProps = PublicPageProps &
    PublicPageConfig & { children: ReactNode };

/**
 * The persistent layout of the public site: the document's title and
 * description, and the site's header, main and footer with the links the
 * server gives (App\Site\PublicPage). Inertia keeps it in place from one
 * public page to the next, so the header and footer are never rebuilt;
 * only the page inside <main> changes, with its transition.
 *
 * A page takes it with `publicPage()`, which is also the one place where
 * the page states its header, scenery and transition.
 */
export default function PublicLayout({
    site,
    meta,
    header = 'solid',
    transition,
    scenery,
    children,
}: PublicLayoutProps) {
    return (
        <>
            <Head>
                <title>{meta.title}</title>
                {meta.description && (
                    <meta
                        head-key="description"
                        name="description"
                        content={meta.description}
                    />
                )}
            </Head>
            <SiteLayout
                siteName={site.name}
                homeHref="/"
                nav={site.nav}
                footerLinks={site.footer}
                header={header}
            >
                <PageTransition transition={transition} scenery={scenery}>
                    {children}
                </PageTransition>
            </SiteLayout>
        </>
    );
}

/**
 * The layout of a public page, for its `layout` property:
 *
 *     Gallery.layout = publicPage({ header: 'overlay', transition: … });
 *
 * or, when it depends on what the server sent:
 *
 *     Page.layout = (props: PageProps) => publicPage({ … });
 */
export function publicPage(config: PublicPageConfig = {}) {
    return [ThemedLayout, [PublicLayout, config]] as const;
}
