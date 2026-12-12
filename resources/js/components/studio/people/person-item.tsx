import { router } from '@inertiajs/react';
import { KeyRound, Mail, Power, PowerOff, UserCog } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ConfirmDialog, ItemListRow } from '@/components/studio';
import { serverSpoke } from '@/hooks/use-flash-toast';
import { PersonStateLabel } from '@/components/studio/people/person-state';
import { RoleChoices } from '@/components/studio/people/role-choices';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { friendlyDateInSentence } from '@/lib/friendly-date';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import {
    disable,
    enable,
    resetTwoFactor,
    role as changeRole,
    setUpLink,
} from '@/routes/studio/people';
import type { PersonRow, StudioRole } from '@/types';

/** People actions keep their refusals apart from the invitation form. */
export const PEOPLE_ERROR_BAG = 'people';

type Props = {
    person: PersonRow;
    busy: boolean;
    onBusy: (busy: boolean) => void;
    /** A refusal from the server, in words, to show above the list. */
    onRefused: (message: string) => void;
};

/**
 * One person: who they are, their role and state, whether two-factor sign-in
 * is set up, and the actions the server allows the person looking, each
 * behind a question that says what will happen. What is not allowed is said
 * in words instead.
 */
export function PersonItem({ person, busy, onBusy, onRefused }: Props) {
    const act = (
        url: string,
        method: 'post' | 'put',
        data: object,
        done: string,
        sent = submission(),
    ) =>
        // Settles when the server has answered: the question that was
        // asked waits with it (ConfirmDialog).
        new Promise<void>((answered) =>
            router.visit(url, {
                method,
                data: data as Record<string, string>,
                errorBag: PEOPLE_ERROR_BAG,
                headers: sent.headers,
                preserveScroll: true,
                // router.visit, unlike router.post, does not keep the page's
                // state by default: People would be drawn afresh and the refusal
                // shown above the list ("That was not done.") would be lost.
                preserveState: true,
                onStart: () => onBusy(true),
                onFinish: () => {
                    onBusy(false);
                    answered();
                },
                onError: (errors) =>
                    onRefused(
                        Object.values(errors)[0] ??
                            'That could not be done. Please try again.',
                    ),
                onSuccess: (page) => {
                    if (!sent.confirmed()) {
                        onRefused(ACTION_NOT_CONFIRMED);
                    } else if (!serverSpoke(page)) {
                        toast.success(done);
                    }
                },
            }),
        );

    const reasons = Array.from(
        new Set(
            [
                person.note,
                person.roleReason,
                person.disable?.allowed === false
                    ? person.disable.reason
                    : null,
                person.enable?.allowed === false ? person.enable.reason : null,
            ].filter((reason): reason is string => Boolean(reason)),
        ),
    );

    const twoFactorWords = person.twoFactor
        ? 'Second step for signing in is set up'
        : person.setUpLink === null
          ? 'Second step for signing in not set up yet'
          : person.setUpLink.expired
            ? 'Second step for signing in not set up yet. Their set-up link no longer works'
            : `Second step for signing in not set up yet. Their set-up link works until ${friendlyDateInSentence(person.setUpLink.expiresAt)}`;

    return (
        <ItemListRow
            title={
                <>
                    {person.name}
                    {person.isYou && (
                        <span className="font-normal text-muted-foreground">
                            {' '}
                            (you)
                        </span>
                    )}
                </>
            }
            meta={<span className="wrap-anywhere">{person.email}</span>}
            aside={
                <PersonStateLabel
                    state={person.disabled ? 'disabled' : 'active'}
                />
            }
        >
            <div className="space-y-3" data-test={`person-${person.id}`}>
                <p className="text-base">
                    <span className="font-semibold">{person.roleLabel}</span>
                    <span className="text-muted-foreground">
                        {' · '}
                        {twoFactorWords}
                    </span>
                </p>

                <div className="flex flex-wrap items-center gap-2 [&_[data-slot=button]]:text-base">
                    {person.roles.length > 0 && (
                        <RoleDialog
                            person={person}
                            busy={busy}
                            onChoose={(role, label) =>
                                act(
                                    changeRole.url(person.id),
                                    'put',
                                    { role },
                                    `${person.name} is now an ${label.toLowerCase()}.`,
                                )
                            }
                        />
                    )}

                    {person.disable?.allowed && (
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    aria-label={`Turn off ${person.name}’s account…`}
                                >
                                    <PowerOff aria-hidden="true" />
                                    Turn off…
                                </Button>
                            }
                            title={`Turn off ${person.name}’s account?`}
                            description={`${person.name} is signed out everywhere at once and cannot sign in until the account is turned back on. Nothing they made is removed.`}
                            confirmLabel="Turn off the account"
                            tone="destructive"
                            onConfirm={() =>
                                act(
                                    disable.url(person.id),
                                    'post',
                                    {},
                                    `${person.name}’s account is turned off.`,
                                )
                            }
                        />
                    )}

                    {person.enable?.allowed && (
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    aria-label={`Turn back on ${person.name}’s account…`}
                                >
                                    <Power aria-hidden="true" />
                                    Turn back on…
                                </Button>
                            }
                            title={`Turn ${person.name}’s account back on?`}
                            description={`${person.name} can sign in again with their password and second step. Computers and phones they trusted before will ask them for a code again.`}
                            confirmLabel="Turn it back on"
                            onConfirm={() =>
                                act(
                                    enable.url(person.id),
                                    'post',
                                    {},
                                    `${person.name}’s account is on again.`,
                                )
                            }
                        />
                    )}

                    {person.resetTwoFactor?.allowed && (
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    aria-label={`Reset second step for ${person.name}…`}
                                >
                                    <KeyRound aria-hidden="true" />
                                    Reset second step…
                                </Button>
                            }
                            title={`Reset ${person.name}’s second step for signing in?`}
                            description={`Their authenticator app, recovery codes and passkeys stop working, and they are signed out everywhere. They are emailed a link to set up a new second step. Their password stays the same. Do this only after speaking to ${person.name}.`}
                            confirmLabel="Reset their second step"
                            tone="destructive"
                            onConfirm={() =>
                                act(
                                    resetTwoFactor.url(person.id),
                                    'post',
                                    {},
                                    `${person.name}’s second step is reset. They have been emailed a set-up link.`,
                                )
                            }
                        />
                    )}

                    {person.sendSetUpLink?.allowed && (
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    aria-label={`Send a new set-up link to ${person.name}…`}
                                >
                                    <Mail aria-hidden="true" />
                                    Send a new set-up link…
                                </Button>
                            }
                            title={`Send ${person.name} a new set-up link?`}
                            description={`${person.name} is emailed a new link to finish setting up their sign-in. Any link sent before stops working.`}
                            confirmLabel="Send the link"
                            onConfirm={() =>
                                act(
                                    setUpLink.url(person.id),
                                    'post',
                                    {},
                                    `A new set-up link was emailed to ${person.name}.`,
                                )
                            }
                        />
                    )}
                </div>

                {reasons.length > 0 && (
                    <ul
                        className="space-y-1 text-base text-muted-foreground"
                        data-test="reasons"
                    >
                        {reasons.map((reason) => (
                            <li key={reason}>{reason}</li>
                        ))}
                    </ul>
                )}
            </div>
        </ItemListRow>
    );
}

/**
 * "Change role…": the roles the server allows for this person, one chosen,
 * then confirmed.
 */
function RoleDialog({
    person,
    busy,
    onChoose,
}: {
    person: PersonRow;
    busy: boolean;
    onChoose: (role: StudioRole, label: string) => void;
}) {
    const [open, setOpen] = useState(false);
    const [chosen, setChosen] = useState<StudioRole | null>(null);
    const label = person.roles.find((role) => role.value === chosen)?.label;

    return (
        <Dialog
            open={open}
            onOpenChange={(value) => {
                setOpen(value);
                setChosen(null);
            }}
        >
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    disabled={busy}
                    aria-label={`Change role of ${person.name}…`}
                >
                    <UserCog aria-hidden="true" />
                    Change role…
                </Button>
            </DialogTrigger>
            <DialogContent className="gap-6 sm:max-w-xl">
                <DialogHeader className="gap-3 pr-8 text-left">
                    <DialogTitle className="text-2xl leading-snug">
                        Change {person.name}’s role
                    </DialogTitle>
                    <DialogDescription className="text-base text-muted-foreground">
                        Now: {person.roleLabel}. The change applies the next
                        time they open a page.
                    </DialogDescription>
                </DialogHeader>
                <RoleChoices
                    legend="What may they do?"
                    name={`role-${person.id}`}
                    roles={person.roles}
                    value={chosen}
                    onChange={setChosen}
                />
                <DialogFooter className="gap-3 [&_[data-slot=button]]:text-base">
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        onClick={() => setOpen(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        size="lg"
                        disabled={chosen === null || busy}
                        onClick={() => {
                            if (chosen !== null && label !== undefined) {
                                onChoose(chosen, label);
                                setOpen(false);
                            }
                        }}
                    >
                        {label
                            ? `Make them an ${label.toLowerCase()}`
                            : 'Change role'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
