import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { Send, X } from 'lucide-react';
import { toast } from 'sonner';
import { ConfirmDialog, ItemListRow } from '@/components/studio';
import { PEOPLE_ERROR_BAG } from '@/components/studio/people/person-item';
import { serverSpoke } from '@/hooks/use-flash-toast';
import { PersonStateLabel } from '@/components/studio/people/person-state';
import { Button } from '@/components/ui/button';
import { friendlyDateInSentence } from '@/lib/friendly-date';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import { cancel, resend } from '@/routes/studio/people/invitations';
import type { InvitationRow } from '@/types';

type Props = {
    invitation: InvitationRow;
    busy: boolean;
    onBusy: (busy: boolean) => void;
    onRefused: (message: string) => void;
};

/**
 * Someone invited who has not joined yet: send the invitation again (a new
 * link; the old one stops working) or cancel it.
 */
export function InvitationItem({ invitation, busy, onBusy, onRefused }: Props) {
    const options = (done: string, sent = submission()) => ({
        errorBag: PEOPLE_ERROR_BAG,
        headers: sent.headers,
        preserveScroll: true,
        onStart: () => onBusy(true),
        onFinish: () => onBusy(false),
        onError: (errors: Record<string, string>) =>
            onRefused(
                Object.values(errors)[0] ??
                    'That could not be done. Please try again.',
            ),
        onSuccess: (page: Page) => {
            if (!sent.confirmed()) {
                onRefused(ACTION_NOT_CONFIRMED);
            } else if (!serverSpoke(page)) {
                toast.success(done);
            }
        },
    });

    const reasons = Array.from(
        new Set(
            [
                invitation.resend.allowed ? null : invitation.resend.reason,
                invitation.cancel.allowed ? null : invitation.cancel.reason,
            ].filter((reason): reason is string => Boolean(reason)),
        ),
    );

    return (
        <ItemListRow
            title={invitation.name}
            meta={<span className="wrap-anywhere">{invitation.email}</span>}
            aside={
                <PersonStateLabel
                    state={invitation.expired ? 'expired' : 'invited'}
                />
            }
        >
            <div
                className="space-y-3"
                data-test={`invitation-${invitation.id}`}
            >
                <p className="text-base">
                    <span className="font-semibold">
                        {invitation.roleLabel}
                    </span>
                    <span className="text-muted-foreground">
                        {invitation.invitedBy &&
                            ` · Invited by ${invitation.invitedBy}`}
                        {invitation.expired
                            ? ' · The link stopped working '
                            : ' · The link works until '}
                        <time dateTime={invitation.expiresAt}>
                            {friendlyDateInSentence(invitation.expiresAt)}
                        </time>
                    </span>
                </p>

                <div className="flex flex-wrap items-center gap-2 [&_[data-slot=button]]:text-base">
                    {invitation.resend.allowed && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            aria-label={`Send again: the invitation to ${invitation.name}`}
                            onClick={() =>
                                router.post(
                                    resend.url(invitation.id),
                                    {},
                                    options(
                                        `The invitation was sent again to ${invitation.email}. The earlier link no longer works.`,
                                    ),
                                )
                            }
                        >
                            <Send aria-hidden="true" />
                            Send again
                        </Button>
                    )}

                    {invitation.cancel.allowed && (
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    aria-label={`Cancel invitation to ${invitation.name}…`}
                                >
                                    <X aria-hidden="true" />
                                    Cancel invitation…
                                </Button>
                            }
                            title={`Cancel the invitation to ${invitation.name}?`}
                            description="The link in the email stops working. You can invite them again later."
                            confirmLabel="Cancel the invitation"
                            cancelLabel="Keep it"
                            // The question waits for the server's
                            // answer (ConfirmDialog).
                            onConfirm={() =>
                                new Promise<void>((answered) => {
                                    const sending = options(
                                        `The invitation to ${invitation.name} is cancelled.`,
                                    );

                                    router.delete(cancel.url(invitation.id), {
                                        ...sending,
                                        onFinish: () => {
                                            sending.onFinish();
                                            answered();
                                        },
                                    });
                                })
                            }
                        />
                    )}
                </div>

                {reasons.length > 0 && (
                    <ul className="space-y-1 text-base text-muted-foreground">
                        {reasons.map((reason) => (
                            <li key={reason}>{reason}</li>
                        ))}
                    </ul>
                )}
            </div>
        </ItemListRow>
    );
}
