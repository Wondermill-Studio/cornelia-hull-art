import { here, pageProblemWords } from '@/components/page-problem';
import type { PageProblemCause } from '@/components/page-problem';
import { MoreLink } from '@/components/site/site-link';

/**
 * In a public page's place when it cannot be shown, inside the site's
 * header and footer (components/page-problem.tsx says when). Modelled on
 * the "not found" page (pages/site/not-found.tsx).
 */
export function SitePageProblem({
    cause = 'failed',
}: {
    cause?: PageProblemCause;
}) {
    return (
        <section
            role="alert"
            aria-labelledby="page-problem-title"
            data-test="page-problem"
            data-cause={cause}
            className="mx-auto flex w-full max-w-3xl flex-col items-center gap-5 px-5 pt-20 pb-24 text-center sm:px-10 lg:pt-28"
        >
            <h1 id="page-problem-title" className="text-h1 text-balance">
                {pageProblemWords[cause].title}
            </h1>
            <p className="max-w-xl text-body text-muted-foreground">
                {pageProblemWords[cause].site}
            </p>
            <div className="flex flex-wrap justify-center gap-x-7 gap-y-2">
                {/* A fresh load of the page, not a visit inside this one. */}
                <MoreLink native href={here()} plain>
                    Load this page again
                </MoreLink>
                <MoreLink href="/gallery">Go to the gallery</MoreLink>
                <MoreLink href="/">Home</MoreLink>
            </div>
        </section>
    );
}
