import { X } from 'lucide-react';
import { PlacedNotice } from '@/components/placed-notice';
import { focusRing } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import {
    dismissProblem,
    problemIsOutOfDate,
    problemWords,
    useVisitProblem,
} from '@/lib/visit-problems';

const siteAction = cn(
    'cursor-pointer text-body font-semibold text-link underline-offset-4 hover:underline',
    focusRing,
);

/** The notice in the public site's dress. In the public layout, once. */
export function SiteProblemNotice() {
    const problem = useVisitProblem();

    if (problem === null) {
        return null;
    }

    const { headline, detail } = problemWords(problem, 'the site');

    return (
        <PlacedNotice where="foot">
            <div
                key={problem.id}
                role="alert"
                data-test="visit-problem"
                data-problem={problem.kind}
                className="pointer-events-auto flex w-full max-w-xl items-start gap-3 rounded-tile border border-destructive bg-card p-4 text-card-foreground shadow-lg sm:gap-4 sm:p-5"
            >
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <p className="text-body font-semibold text-destructive-foreground">
                        {headline}
                    </p>
                    <p className="text-body">{detail}</p>
                    {(problem.retry || problemIsOutOfDate(problem)) && (
                        <p className="pt-1">
                            {problem.retry ? (
                                <button
                                    type="button"
                                    onClick={problem.retry}
                                    className={siteAction}
                                >
                                    Try again
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => window.location.reload()}
                                    className={siteAction}
                                >
                                    Load the page again
                                </button>
                            )}
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={dismissProblem}
                    aria-label="Close this message"
                    className={cn(
                        '-m-1.5 inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full text-muted-foreground hover:text-foreground',
                        focusRing,
                    )}
                >
                    <X aria-hidden="true" className="size-5" />
                </button>
            </div>
        </PlacedNotice>
    );
}
