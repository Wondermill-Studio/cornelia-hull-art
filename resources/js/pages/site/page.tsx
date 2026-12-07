import { RichTextBlocks } from '@/components/rich-text/rich-text-blocks';
import { publicPage } from '@/layouts/public-layout';
import type { PageTransitionConfig } from '@/motion';
import type { PublicPageContent, PublicPageProps } from '@/types';

type PageProps = PublicPageProps & { page: PublicPageContent };

/*
 * Pages with a transition of their own, by address (docs/motion.md); the
 * others take the default. Her biography turns into view from the left,
 * like a pane of a View-Master.
 */
const transitions: Partial<Record<string, PageTransitionConfig>> = {
    about: { preset: 'turn-left' },
};

/**
 * One of her published pages (About, or her own): its main text with its
 * pictures, as App\Pages\PageBodyRenderer::forSite() gives it. Contact is
 * a page of its own, with its form (pages/site/contact.tsx).
 */
export default function Page({ page }: PageProps) {
    return (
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
                <RichTextBlocks blocks={page.body} className="max-w-prose" />
            )}
        </article>
    );
}

Page.layout = (props: PageProps) =>
    publicPage({ transition: transitions[props.page.slug] });
