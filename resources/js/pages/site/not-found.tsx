import { MoreLink } from '@/components/site/site-link';
import PublicLayout from '@/layouts/public-layout';
import type { PublicPageProps } from '@/types';

/**
 * "Not found", in the site's theme, for any address with nothing public to
 * show: one that never existed, and a piece or page that is not on the
 * site. They all look the same (status 404).
 */
export default function NotFound({ site, meta }: PublicPageProps) {
    return (
        <PublicLayout site={site} meta={meta}>
            <section
                aria-labelledby="not-found-title"
                className="mx-auto flex w-full max-w-3xl flex-col items-center gap-5 px-5 pt-20 pb-24 text-center sm:px-10 lg:pt-28"
            >
                <h1 id="not-found-title" className="text-h1 text-balance">
                    This page is not here
                </h1>
                <p className="max-w-xl text-body text-muted-foreground">
                    The address may be mistyped, or what was here is no longer
                    on the site.
                </p>
                <div className="flex flex-wrap justify-center gap-x-7 gap-y-2">
                    <MoreLink href="/gallery">Go to the gallery</MoreLink>
                    <MoreLink href="/">Home</MoreLink>
                </div>
            </section>
        </PublicLayout>
    );
}
