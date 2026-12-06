import { RichTextBlocks } from '@/components/rich-text/rich-text-blocks';
import PublicLayout from '@/layouts/public-layout';
import type { PublicPageContent, PublicPageProps } from '@/types';

type PageProps = PublicPageProps & { page: PublicPageContent };

/**
 * One of her published pages (About, Contact, or her own): its main text
 * with its pictures, as App\Pages\PageBodyRenderer::forSite() gives it.
 * Contact shows its words only; there is no form yet.
 */
export default function Page({ site, meta, page }: PageProps) {
    return (
        <PublicLayout site={site} meta={meta}>
            <article
                aria-labelledby="page-title"
                className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
            >
                <h1 id="page-title" className="text-h1 text-balance">
                    {page.title}
                </h1>
                {page.intro && (
                    <p className="text-lead whitespace-pre-line text-muted-foreground">
                        {page.intro}
                    </p>
                )}
                {page.body && (
                    <RichTextBlocks
                        blocks={page.body}
                        className="max-w-prose"
                    />
                )}
            </article>
        </PublicLayout>
    );
}
