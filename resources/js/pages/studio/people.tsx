import { Head } from '@inertiajs/react';
import { CircleAlert, UserPlus } from 'lucide-react';
import { useRef, useState } from 'react';
import { ItemList, PageHeader } from '@/components/studio';
import { InvitationItem } from '@/components/studio/people/invitation-item';
import { InviteForm } from '@/components/studio/people/invite-form';
import { PersonItem } from '@/components/studio/people/person-item';
import { Button } from '@/components/ui/button';
import type { InvitationRow, PersonRow, StudioRole } from '@/types';

type Props = {
    people: PersonRow[];
    invitations: InvitationRow[];
    /** The roles the person looking may invite. */
    inviteRoles: { value: StudioRole; label: string }[];
    youAreOwner: boolean;
};

/**
 * People (work package 11): everyone who can sign in and everyone invited,
 * what each may do, and inviting someone new. The server decides what each
 * row offers (App\Http\Controllers\Studio\PeopleController); what is not
 * allowed is said in words.
 */
export default function People({
    people,
    invitations,
    inviteRoles,
    youAreOwner,
}: Props) {
    const [busy, setBusy] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);
    const nameRef = useRef<HTMLInputElement>(null);

    const goToInvite = () => {
        document
            .getElementById('invite-heading')
            ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        nameRef.current?.focus({ preventScroll: true });
    };

    const onBusy = (value: boolean) => {
        setBusy(value);

        if (value) {
            setRefusal(null);
        }
    };

    return (
        <>
            <Head title="People" />

            <PageHeader
                title="People"
                description="Everyone who can sign in to the studio, and everyone you have invited."
                action={
                    inviteRoles.length > 0 ? (
                        <Button
                            type="button"
                            size="lg"
                            className="text-base"
                            onClick={goToInvite}
                        >
                            <UserPlus aria-hidden="true" />
                            Invite someone
                        </Button>
                    ) : undefined
                }
            />

            <div className="space-y-10">
                <section aria-labelledby="people-heading" className="space-y-4">
                    <h2 id="people-heading" className="sr-only">
                        Everyone
                    </h2>

                    {!youAreOwner && (
                        <p
                            className="max-w-prose text-base text-muted-foreground"
                            data-test="owner-only-note"
                        >
                            You can invite editors, and turn an editor’s account
                            off or back on. Only an owner can look after owners
                            and administrators, change anyone’s role, reset
                            someone’s second step for signing in, or send a
                            set-up link.
                        </p>
                    )}

                    {refusal && (
                        <p
                            role="alert"
                            className="flex items-start gap-2 rounded-xl border-l-4 border-destructive bg-card p-4 text-base font-medium text-destructive-foreground"
                        >
                            <CircleAlert
                                aria-hidden="true"
                                className="mt-0.5 size-5 shrink-0"
                            />
                            <span>That was not done. {refusal}</span>
                        </p>
                    )}

                    <ItemList label="People">
                        {people.map((person) => (
                            <PersonItem
                                key={person.id}
                                person={person}
                                busy={busy}
                                onBusy={onBusy}
                                onRefused={setRefusal}
                            />
                        ))}
                    </ItemList>
                </section>

                {invitations.length > 0 && (
                    <section
                        aria-labelledby="invitations-heading"
                        className="space-y-4"
                    >
                        <h2
                            id="invitations-heading"
                            className="text-2xl font-semibold"
                        >
                            Invited, not yet joined
                        </h2>
                        <ItemList label="Invitations">
                            {invitations.map((invitation) => (
                                <InvitationItem
                                    key={invitation.id}
                                    invitation={invitation}
                                    busy={busy}
                                    onBusy={onBusy}
                                    onRefused={setRefusal}
                                />
                            ))}
                        </ItemList>
                    </section>
                )}

                {inviteRoles.length > 0 && (
                    <section
                        aria-labelledby="invite-heading"
                        className="scroll-mt-6 space-y-4"
                    >
                        <div className="space-y-2">
                            <h2
                                id="invite-heading"
                                className="text-2xl font-semibold"
                            >
                                Invite someone
                            </h2>
                            <p className="max-w-prose text-base text-muted-foreground">
                                They are emailed a link to choose their
                                password. It works once, for three days. Then
                                they set up a second step for signing in.
                            </p>
                        </div>
                        <InviteForm roles={inviteRoles} nameRef={nameRef} />
                    </section>
                )}
            </div>
        </>
    );
}
