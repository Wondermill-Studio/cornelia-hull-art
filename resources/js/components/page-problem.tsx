import { Link } from '@inertiajs/react';
import { Component } from 'react';
import type { ComponentType, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { endArrival } from '@/lib/arrival';
import { home as studioHome } from '@/routes/studio';

/*
 * What stands in for a page that cannot be shown, inside the frame the
 * page would have had (D-163; the design audit's AU-02): the public site's
 * header and footer, the studio's menu, or the sign-in frame. Two causes,
 * the same place:
 *
 * - the page failed while it was being drawn (a boundary in each layout
 *   catches it: `PageErrorBoundary` here, and the page transition's own
 *   for public pages, motion/page-transition.tsx);
 * - the page's script could not be fetched (app.tsx gives the page one of
 *   the `…PageNotLoaded` components instead).
 *
 * Either way the way out is to load the page again, which she chooses;
 * nothing reloads by itself.
 *
 * The public site's presentation is components/site/site-page-problem.tsx,
 * apart from this file: the studio must not load the public site's parts
 * (its page transition brings the animation code with it).
 */

export type PageProblemCause = 'failed' | 'not-loaded';

type Cause = PageProblemCause;

export const pageProblemWords: Record<
    Cause,
    { title: string; site: string; studio: string }
> = {
    failed: {
        title: 'Something went wrong on this page',
        site: 'The rest of the site is still here. Load the page again, or go on to another.',
        studio: 'The rest of the studio is still here, and everything already saved is safe. Load the page again, or go on to another.',
    },
    'not-loaded': {
        title: 'This page did not load',
        site: 'Part of it could not be fetched. Check your connection, then load the page again.',
        studio: 'Part of it could not be fetched. Check your connection, then load the page again.',
    },
};

const words = pageProblemWords;

/** The address in the address bar; on the server, the page itself. */
export function here(): string {
    return typeof window === 'undefined' ? '' : window.location.href;
}

/** In the studio's frame, and in the sign-in frame (`plain`: no way on into the studio). */
export function StudioPageProblem({
    cause = 'failed',
    plain = false,
}: {
    cause?: Cause;
    plain?: boolean;
}) {
    return (
        <div
            role="alert"
            data-test="page-problem"
            data-cause={cause}
            className="flex flex-col items-start gap-4 rounded-xl border-2 border-border p-6 sm:p-8"
        >
            {/* The sign-in frame has the page's heading already. */}
            {!plain && (
                <h1 className="text-2xl font-semibold">{words[cause].title}</h1>
            )}
            <p className="max-w-prose text-base">{words[cause].studio}</p>
            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                <Button asChild size="lg">
                    <a href={here()}>Load this page again</a>
                </Button>
                {!plain && (
                    <Button asChild size="lg" variant="outline">
                        <Link href={studioHome()}>
                            Go to the studio’s first page
                        </Link>
                    </Button>
                )}
            </div>
        </div>
    );
}

type BoundaryProps = {
    /**
     * Another value means another try: the page Inertia holds now. A page
     * that failed is built afresh when the next page, or the same one with
     * new data, arrives: once also when it was that data which made it
     * fail (what the page kept from before no longer fitting it is the
     * likeliest cause, and a page built afresh keeps nothing).
     */
    resetKey: unknown;
    fallback: ReactNode;
    children: ReactNode;
};

/**
 * Catches a failure in the page inside a layout, so the layout stays. React
 * reports the failure in the console as usual.
 */
export class PageErrorBoundary extends Component<
    BoundaryProps,
    { failed: boolean }
> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidUpdate(previous: BoundaryProps) {
        if (this.state.failed && previous.resetKey !== this.props.resetKey) {
            this.setState({ failed: false });
        }
    }

    render() {
        return this.state.failed ? this.props.fallback : this.props.children;
    }
}

/**
 * With no frame to count on: a plain page in the colours already on the
 * document.
 */
function PlainProblem({ cause }: { cause: Cause | 'application' }) {
    return (
        <div
            role="alert"
            data-test={cause === 'application' ? 'app-problem' : 'page-problem'}
            data-cause={cause === 'application' ? undefined : cause}
            className="mx-auto flex min-h-svh max-w-xl flex-col items-center justify-center gap-5 bg-background p-6 text-center text-foreground"
        >
            <h1 className="text-2xl font-semibold">
                {cause === 'application'
                    ? 'Something went wrong'
                    : words[cause].title}
            </h1>
            <p className="text-base">
                {cause === 'application'
                    ? 'This page could not be shown. Load it again; if that does not help, please come back in a little while.'
                    : words[cause].site}
            </p>
            <p className="flex flex-wrap justify-center gap-x-7 gap-y-2 text-base font-semibold">
                <a
                    href={here()}
                    className="underline underline-offset-4 outline-offset-4 focus-visible:outline-2 focus-visible:outline-ring"
                >
                    Load the page again
                </a>
                <a
                    href="/"
                    className="underline underline-offset-4 outline-offset-4 focus-visible:outline-2 focus-visible:outline-ring"
                >
                    Home
                </a>
            </p>
        </div>
    );
}

/**
 * The last resort, around the whole application: something outside every
 * page failed (a layout, the header). No frame can be counted on.
 */
export class AppErrorBoundary extends Component<
    { children: ReactNode },
    { failed: boolean }
> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    // The first page is on the screen, or the words in its place: what
    // covered a public page until then lifts (lib/arrival.ts).
    componentDidMount() {
        endArrival();
    }

    render() {
        return this.state.failed ? (
            <PlainProblem cause="application" />
        ) : (
            this.props.children
        );
    }
}

/*
 * The stand-ins for a page whose script could not be fetched (app.tsx).
 * The public site's is offered by its layout when that is loaded
 * (layouts/public-layout.tsx), so that this file, which the studio loads
 * too, does not bring the public site's parts with it. Until then (the
 * very first page of a visit did not load) a public page gets the plain
 * one.
 */

export function StudioPageNotLoaded() {
    return <StudioPageProblem cause="not-loaded" />;
}

export function SignInPageNotLoaded() {
    return <StudioPageProblem cause="not-loaded" plain />;
}

SignInPageNotLoaded.layout = { title: 'This page did not load' };

function PlainPageNotLoaded() {
    return <PlainProblem cause="not-loaded" />;
}

let offered: ComponentType | null = null;

export function offerSitePageNotLoaded(standIn: ComponentType): void {
    offered = standIn;
}

export function sitePageNotLoaded(): ComponentType {
    return offered ?? PlainPageNotLoaded;
}
