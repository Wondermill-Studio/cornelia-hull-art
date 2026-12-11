import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { offerSitePageNotLoaded } from '@/components/page-problem';
import { SitePageProblem } from '@/components/site/site-page-problem';
import { SiteProblemNotice } from '@/components/site/site-problem-notice';
import SiteLayout from '@/layouts/site-layout';
import ThemedLayout from '@/layouts/themed-layout';
import { PageTransition } from '@/motion';
import type { PageTransitionConfig, SceneRest } from '@/motion';
import type { PageMeta, PublicPageProps } from '@/types';

/** What a public page says about itself to the layout around it. */
export type PublicPageConfig = {
    /** `overlay` when the page opens with scenery; otherwise `solid`. */
    header?: 'overlay' | 'solid';
    /** Override the footer scenery register (`shoreline` on overlay, `quiet` on solid). */
    footerScenery?: 'shoreline' | 'quiet';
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

/** In a page's place when it fails while being drawn; header and footer stay. */
const pageProblem = <SitePageProblem />;

type PublicLayoutProps = PublicPageProps &
    PublicPageConfig & { children: ReactNode };

/**
 * The persistent layout of the public site: the document's title and
 * description, and the site's header, main and footer with the links the
 * server gives (App\Site\PublicPage). Inertia keeps it in place from one
 * public page to the next, so the header and footer are never rebuilt;
 * only the page inside <main> changes, with its transition.
 *
 * It also holds what a visitor is shown when something fails (D-163): a
 * page that fails while being drawn is replaced, inside <main>, by a
 * sentence and the ways on; a page that cannot be opened or a form that
 * cannot be sent is said in a notice over the page, which stays as it is.
 *
 * A page takes it with `publicPage()`, which is also the one place where
 * the page states its header, scenery and transition.
 */
export default function PublicLayout({
    site,
    meta,
    header = 'solid',
    footerScenery,
    transition,
    scenery,
    children,
}: PublicLayoutProps) {
    return (
        <>
            <PageHead site={site.name} meta={meta} />
            <SiteLayout
                siteName={site.name}
                homeHref="/"
                nav={site.nav}
                footerLinks={site.footer}
                header={header}
                footerScenery={footerScenery}
            >
                <PageTransition
                    transition={transition}
                    scenery={scenery}
                    fallback={pageProblem}
                >
                    {children}
                </PageTransition>
            </SiteLayout>
            <SiteProblemNotice />
        </>
    );
}

/**
 * The document head of a public page, kept in step with the page shown
 * as pages change. The same tags, with the same head-keys, are in the
 * first response already (resources/views/app.blade.php): that is what a
 * search engine or a link preview reads.
 */
function PageHead({ site, meta }: { site: string; meta: PageMeta }) {
    const { title, description, canonical, robots, image } = meta;
    const tags: [string, 'name' | 'property', string | undefined][] = [
        ['description', 'name', description],
        ['robots', 'name', robots],
        ['og:url', 'property', canonical],
        ['og:type', 'property', 'website'],
        ['og:site_name', 'property', site],
        ['og:title', 'property', title],
        ['og:description', 'property', description],
        ['og:image', 'property', image?.url],
        ['og:image:width', 'property', image && String(image.width)],
        ['og:image:height', 'property', image && String(image.height)],
        ['og:image:alt', 'property', image?.alt],
        ['twitter:card', 'name', image ? 'summary_large_image' : 'summary'],
        ['twitter:title', 'name', title],
        ['twitter:description', 'name', description],
        ['twitter:image', 'name', image?.url],
        ['twitter:image:alt', 'name', image?.alt],
    ];

    return (
        <Head>
            <title>{title}</title>
            {canonical && (
                <link head-key="canonical" rel="canonical" href={canonical} />
            )}
            {tags.map(([key, attribute, content]) =>
                content === undefined ? null : attribute === 'name' ? (
                    <meta
                        key={key}
                        head-key={key}
                        name={key}
                        content={content}
                    />
                ) : (
                    <meta
                        key={key}
                        head-key={key}
                        property={key}
                        content={content}
                    />
                ),
            )}
        </Head>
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

/**
 * In the place of a public page whose script could not be fetched
 * (app.tsx), in this layout: it needs only what the server sends with
 * every public page.
 */
function SitePageNotLoaded() {
    return <SitePageProblem cause="not-loaded" />;
}

SitePageNotLoaded.layout = publicPage();

offerSitePageNotLoaded(SitePageNotLoaded);
