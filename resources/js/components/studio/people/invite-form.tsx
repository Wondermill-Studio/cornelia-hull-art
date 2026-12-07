import { router } from '@inertiajs/react';
import { Send } from 'lucide-react';
import type { FormEvent, Ref } from 'react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Field } from '@/components/studio';
import { serverSpoke } from '@/hooks/use-flash-toast';
import { RoleChoices } from '@/components/studio/people/role-choices';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NOT_CONFIRMED, submission } from '@/lib/submission';
import { store } from '@/routes/studio/people/invitations';
import type { StudioRole } from '@/types';

/** The invitation form's errors stay apart from the list's. */
const ERROR_BAG = 'invite';

type Props = {
    /** Only the roles this person may invite (UserPolicy::invite). */
    roles: { value: StudioRole; label: string }[];
    nameRef?: Ref<HTMLInputElement>;
};

/**
 * Invite someone by name, email address and role. They are emailed a link
 * that works once, for three days, to choose their password.
 */
export function InviteForm({ roles, nameRef }: Props) {
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [role, setRole] = useState<StudioRole | null>(
        roles.some((choice) => choice.value === 'editor') ? 'editor' : null,
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const sent = submission();

        router.post(
            store.url(),
            { name, email, role: role ?? '' },
            {
                errorBag: ERROR_BAG,
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => {
                    setSending(true);
                    setErrors({});
                },
                onFinish: () => setSending(false),
                onError: setErrors,
                onSuccess: (page) => {
                    if (!sent.confirmed()) {
                        toast.error(NOT_CONFIRMED);

                        return;
                    }

                    // On a test site that withholds the email, the server
                    // says so instead (App\Support\MailNotSent).
                    if (!serverSpoke(page)) {
                        toast.success(
                            `The invitation is on its way to ${email.trim()}.`,
                        );
                    }

                    setName('');
                    setEmail('');
                },
            },
        );
    };

    return (
        <form onSubmit={submit} noValidate className="grid max-w-2xl gap-6">
            <Field label="Their name" error={errors.name}>
                <Input
                    ref={nameRef}
                    name="name"
                    value={name}
                    autoComplete="off"
                    maxLength={255}
                    onChange={(event) => setName(event.target.value)}
                />
            </Field>
            <Field
                label="Their email address"
                hint="The invitation is sent here. They will sign in with it."
                error={errors.email}
            >
                <Input
                    name="email"
                    type="email"
                    value={email}
                    autoComplete="off"
                    maxLength={255}
                    onChange={(event) => setEmail(event.target.value)}
                />
            </Field>
            <RoleChoices
                legend="What may they do?"
                name="invite-role"
                roles={roles}
                value={role}
                onChange={setRole}
                error={errors.role}
            />
            <div>
                <Button
                    type="submit"
                    size="lg"
                    className="text-base"
                    disabled={sending}
                >
                    <Send aria-hidden="true" />
                    Send the invitation
                </Button>
            </div>
        </form>
    );
}
