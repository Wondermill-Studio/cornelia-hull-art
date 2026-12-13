import { CircleAlert, ExternalLink, LogIn } from 'lucide-react';
import { DecisionDialog } from '@/components/studio/decision-dialog';
import { showUndoMessage } from '@/components/studio/undo-message';
import { Button } from '@/components/ui/button';
import type { RecordSaver } from '@/hooks/use-record-saver';
import type { Values } from '@/lib/saving/save-queue';

/** "3:42 pm", or "2 December at 3:42 pm" for another day. */
export function whenChanged(time: number, now: Date = new Date()): string {
    const date = new Date(time);
    const clock = new Intl.DateTimeFormat('en-GB', {
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
    }).format(date);

    if (date.toDateString() === now.toDateString()) {
        return clock;
    }

    const day = new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'long',
    }).format(date);

    return `${day} at ${clock}`;
}

/**
 * The questions the save queue may need her to answer, for any editor built
 * on useRecordSaver(): recovery data from an earlier visit, a conflict with
 * changes made somewhere else, and leaving with changes not stored. Put it
 * once on the screen.
 */
export function RecordSaverDialogs<V extends Values>({
    saver,
}: {
    saver: RecordSaver<V>;
}) {
    const { noun } = saver;
    const offer = saver.recoveryOffer;
    const leave = saver.leave;
    const file = saver.uploadNoun ?? 'file';
    const words = leaveWords(leave, noun, file);

    return (
        <>
            <DecisionDialog
                open={offer !== null}
                title={
                    offer
                        ? `You have changes from ${whenChanged(offer.changedAt)} that weren’t saved.`
                        : ''
                }
                description={
                    offer?.serverIsNewer
                        ? `This ${noun} has been saved since then, here or somewhere else. Restoring these changes would replace that newer version.`
                        : 'They were kept in this browser. Restore them to carry on where you left off.'
                }
                choices={[
                    {
                        label: 'Discard',
                        onChoose: saver.discardRecovery,
                        tone: offer?.serverIsNewer ? 'primary' : 'quiet',
                        recommended: offer?.serverIsNewer,
                    },
                    {
                        label: 'Restore them',
                        onChoose: saver.restoreRecovery,
                        tone: offer?.serverIsNewer ? 'quiet' : 'primary',
                        recommended: !offer?.serverIsNewer,
                    },
                ]}
            />

            <DecisionDialog
                open={saver.conflict !== null}
                title={`This ${noun} was changed somewhere else.`}
                description={`It was saved in another tab or by someone else after you started. Show me the latest puts that version here in place of yours. Keep my version saves yours over it.`}
                choices={[
                    {
                        label: 'Keep my version',
                        onChoose: saver.keepMine,
                    },
                    {
                        label: 'Show me the latest',
                        tone: 'primary',
                        recommended: true,
                        onChoose: () => {
                            const mine = saver.showLatest();

                            showUndoMessage({
                                message: `You are looking at the latest version of this ${noun}.`,
                                undoLabel: 'Bring mine back',
                                onUndo: () => saver.setValues(mine),
                            });
                        },
                    },
                ]}
            />

            <DecisionDialog
                open={leave !== null}
                title={words.title}
                description={words.description}
                choices={[
                    {
                        label: words.leave,
                        onChoose: () => leave?.leave(),
                        tone:
                            leave?.kind === 'discard' ? 'destructive' : 'quiet',
                    },
                    {
                        label: 'Stay on this page',
                        onChoose: () => leave?.stay(),
                        tone: 'primary',
                        recommended: true,
                    },
                ]}
            />
        </>
    );
}

function leaveWords(
    leave: RecordSaver<Values>['leave'],
    noun: string,
    file: string,
): { title: string; description: string; leave: string } {
    switch (leave?.kind) {
        case 'discard':
            return {
                title: 'Leave without saving your changes?',
                description: `The ${noun} on the site stays exactly as it was.`,
                leave: 'Discard changes',
            };
        case 'uploading':
            return {
                title:
                    (leave.count ?? 1) === 1
                        ? `A ${file} is still being sent.`
                        : `${leave.count} ${file}s are still being sent.`,
                description: `If you leave now, ${(leave.count ?? 1) === 1 ? `it is not added to the ${noun}` : `they are not added to the ${noun}`}. Stay on this page until ${(leave.count ?? 1) === 1 ? 'it has' : 'they have'} arrived.`,
                leave: `Leave without ${(leave.count ?? 1) === 1 ? 'it' : 'them'}`,
            };
        default:
            return {
                title: 'Your latest changes aren’t saved yet.',
                description: `They are kept in this browser, and you will be offered them when you open this ${noun} again.`,
                leave: 'Leave anyway',
            };
    }
}

/**
 * Says plainly why nothing can be saved for now, when she has to do
 * something about it: signed out, or someone else signed in. Typing goes on
 * meanwhile, and everything is kept in this tab and in recovery data.
 *
 * "Sign in again" opens the sign-in page in a new tab. If the browser
 * blocks that tab, the notice says so and offers an ordinary link to the
 * same page, which opens when she clicks it.
 */
export function SaveProblemNotice<V extends Values>({
    saver,
}: {
    saver: RecordSaver<V>;
}) {
    if (saver.problem === 'stuck') {
        return <NotSavedNotice saver={saver} />;
    }

    if (saver.problem !== 'signed-out' && saver.problem !== 'other-user') {
        return null;
    }

    return (
        <div
            role="alert"
            data-slot="save-problem"
            className="mb-8 flex flex-wrap items-start gap-4 rounded-xl border-2 border-destructive bg-card p-5 text-card-foreground"
        >
            <CircleAlert
                aria-hidden="true"
                className="mt-0.5 size-6 shrink-0 text-destructive-foreground"
            />
            <div className="min-w-0 flex-1 space-y-2">
                <p className="text-lg font-semibold">
                    {saver.problem === 'signed-out'
                        ? 'You were signed out, so your changes are not saved yet.'
                        : 'Someone else is now signed in on this computer, so your changes are not saved yet.'}
                </p>
                <p className="text-base">
                    {saver.signInBlocked
                        ? 'What you typed is safe in this window.'
                        : saver.problem === 'signed-out'
                          ? 'What you typed is safe in this window. Sign in again in the tab that opens; when you come back here, your changes are saved.'
                          : 'What you typed is safe in this window. Sign in again as yourself, then come back here.'}
                </p>
                {saver.signInBlocked ? (
                    <div className="space-y-3 pt-1" data-slot="sign-in-blocked">
                        <p className="text-base">
                            Your browser did not open the sign-in page. It may
                            be set to stop new tabs from opening by themselves.
                            Use this link instead:
                        </p>
                        <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                            <Button asChild size="lg">
                                <a
                                    href={saver.signInUrl}
                                    target="_blank"
                                    rel="noopener"
                                >
                                    <ExternalLink aria-hidden="true" />
                                    Open the sign-in page
                                </a>
                            </Button>
                            <Button
                                type="button"
                                size="lg"
                                variant="outline"
                                onClick={saver.retryNow}
                            >
                                Try now
                            </Button>
                        </div>
                        <p className="text-base">
                            Sign in there, then come back to this tab. Your
                            changes are saved when you come back.
                        </p>
                    </div>
                ) : (
                    <div className="flex flex-wrap gap-3 pt-1 [&_[data-slot=button]]:text-base">
                        <Button
                            type="button"
                            size="lg"
                            onClick={saver.signInAgain}
                        >
                            <LogIn aria-hidden="true" />
                            Sign in again
                        </Button>
                        <Button
                            type="button"
                            size="lg"
                            variant="outline"
                            onClick={saver.retryNow}
                        >
                            Try now
                        </Button>
                    </div>
                )}
            </div>
        </div>
    );
}

/**
 * A change the studio failed to store, again and again: it stopped trying,
 * so her other changes are not held back. What she typed stays in the
 * window and in this browser; the person who looks after the site should
 * hear of it. Her next change is sent as usual; Try again sends this one.
 */
function NotSavedNotice<V extends Values>({
    saver,
}: {
    saver: RecordSaver<V>;
}) {
    return (
        <div
            role="alert"
            data-slot="save-problem"
            data-problem="stuck"
            className="mb-8 flex flex-wrap items-start gap-4 rounded-xl border-2 border-destructive bg-card p-5 text-card-foreground"
        >
            <CircleAlert
                aria-hidden="true"
                className="mt-0.5 size-6 shrink-0 text-destructive-foreground"
            />
            <div className="min-w-0 flex-1 space-y-2">
                <p className="text-lg font-semibold">
                    This change could not be saved.
                </p>
                <p className="text-base">
                    The studio tried several times and could not store it. What
                    you typed is safe in this window and in this browser. Please
                    tell the person who looks after the site. You can keep
                    working: your next change is saved as usual.
                </p>
                <div className="flex flex-wrap gap-3 pt-1 [&_[data-slot=button]]:text-base">
                    <Button
                        type="button"
                        size="lg"
                        variant="outline"
                        onClick={saver.retryNow}
                    >
                        Try again
                    </Button>
                </div>
            </div>
        </div>
    );
}
