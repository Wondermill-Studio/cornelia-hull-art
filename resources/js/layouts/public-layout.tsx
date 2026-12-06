import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import SiteLayout from '@/layouts/site-layout';
import type { PageMeta, SiteChrome } from '@/types';

type PublicLayoutProps = {
    site: SiteChrome;
    meta: PageMeta;
    /** `overlay` when the page opens with scenery; otherwise `solid`. */
    header?: 'overlay' | 'solid';
    children: ReactNode;
};

/**
 * A page of the public site: its title and description in the document
 * head, and the site's header, main and footer around its content, with
 * the links the server gives (App\Site\PublicPage).
 */
export default function PublicLayout({
    site,
    meta,
    header = 'solid',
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
                {children}
            </SiteLayout>
        </>
    );
}
