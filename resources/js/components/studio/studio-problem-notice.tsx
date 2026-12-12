import { usePage } from '@inertiajs/react';
import { CircleAlert, X } from 'lucide-react';
import { PlacedNotice } from '@/components/placed-notice';
import { Button } from '@/components/ui/button';
import {
    dismissProblem,
    problemIsOutOfDate,
    problemWords,
    useVisitProblem,
} from '@/lib/visit-problems';
import { signedInAgain } from '@/routes/studio';

/**
 * The notice in the studio's dress, also for the sign-in pages. In the
 * studio's layouts, once.
 */
export function StudioProblemNotice() {
    const problem = useVisitProblem();
    // Nobody, on a sign-in page.
    const user = usePage().props.auth.user as { id: number } | null;

    if (problem === null) {
        return null;
    }

    const { headline, detail } = problemWords(problem, 'the studio');

    return (
        <PlacedNotice where="lifted">
            <div
                key={problem.id}
                role="alert"
                data-test="visit-problem"
                data-problem={problem.kind}
                className="pointer-events-auto flex w-full max-w-2xl items-start gap-4 rounded-xl border-2 border-destructive bg-card p-5 text-card-foreground shadow-lg"
            >
                <CircleAlert
                    aria-hidden="true"
                    className="mt-0.5 size-6 shrink-0 text-destructive-foreground"
                />
                <div className="min-w-0 flex-1 space-y-2">
                    <p className="text-lg font-semibold">{headline}</p>
                    <p className="text-base">{detail}</p>
                    {(problem.retry ||
                        problemIsOutOfDate(problem) ||
                        problem.kind === 'signed-out') && (
                        <div className="flex flex-wrap gap-3 pt-1 [&_[data-slot=button]]:text-base">
                            {problem.kind === 'signed-out' ? (
                                <Button asChild size="lg">
                                    <a
                                        href={signedInAgain.url(
                                            user === null
                                                ? undefined
                                                : { query: { for: user.id } },
                                        )}
                                        target="_blank"
                                        rel="noopener"
                                    >
                                        Sign in again
                                    </a>
                                </Button>
                            ) : problem.retry ? (
                                <Button
                                    type="button"
                                    size="lg"
                                    onClick={problem.retry}
                                >
                                    Try again
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    size="lg"
                                    variant="outline"
                                    onClick={() => window.location.reload()}
                                >
                                    Load the page again
                                </Button>
                            )}
                        </div>
                    )}
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={dismissProblem}
                    aria-label="Close this message"
                >
                    <X aria-hidden="true" />
                </Button>
            </div>
        </PlacedNotice>
    );
}
