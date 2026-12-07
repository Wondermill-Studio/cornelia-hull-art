import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import EmailController from '@/actions/App/Http/Controllers/Settings/EmailController';
import {
    ActionBar,
    ConfirmDialog,
    Field,
    PageHeader,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { friendlyDate } from '@/lib/friendly-date';
import { NOT_CONFIRMED, submission } from '@/lib/submission';

type Props = {
    email: string;
    pendingEmail: string | null;
    pendingSince: string | null;
    linkMinutes: number;
    /** A test site withheld the link to the pending address. */
    linkNotSent: boolean;
};

/** "today at 3:42 pm", "28 November 2026 at 4:10 pm". */
function sentAt(value: string): string {
    const words = friendlyDate(value);

    return words.charAt(0).toLowerCase() + words.slice(1);
}

/**
 * Changing the address she signs in with. Nothing changes until she opens
 * the link sent to the new address, so a mistyped one locks nobody out.
 */
export default function Email({
    email,
    pendingEmail,
    pendingSince,
    linkMinutes,
    linkNotSent,
}: Props) {
    const [cancelling, setCancelling] = useState(false);
    // A new id for each request (lib/submission.ts).
    const [sent, setSent] = useState(submission);

    return (
        <>
            <Head title="Change email address" />

            <PageHeader
                level={2}
                title="Change email address"
                description={
                    <>
                        You sign in with <strong>{email}</strong>. It stays that
                        way until you open a link we send to the new address.
                    </>
                }
            />

            {pendingEmail && (
                <div
                    role="status"
                    data-test="pending-email"
                    className="mb-8 space-y-4 rounded-xl border border-border bg-muted px-5 py-4"
                >
                    {linkNotSent ? (
                        <p className="text-base" data-test="link-not-sent">
                            You asked to change to{' '}
                            <strong>{pendingEmail}</strong>
                            {pendingSince && ` ${sentAt(pendingSince)}`}. This
                            is a test site that only sends email to listed
                            addresses, so the link was not sent to that address.
                            Your email address stays as it is.
                        </p>
                    ) : (
                        <p className="text-base">
                            We sent a link to <strong>{pendingEmail}</strong>
                            {pendingSince && ` ${sentAt(pendingSince)}`}. Open
                            it within {linkMinutes} minutes, while signed in
                            here, to start signing in with that address.
                        </p>
                    )}
                    <div className="flex flex-wrap gap-3">
                        <Form
                            {...EmailController.store.form()}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="email"
                                        value={pendingEmail}
                                    />
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        size="lg"
                                        disabled={processing}
                                    >
                                        Send the link again
                                    </Button>
                                </>
                            )}
                        </Form>
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="lg"
                                >
                                    Cancel the change…
                                </Button>
                            }
                            title="Cancel the change?"
                            description={`The link sent to ${pendingEmail} will stop working. You keep signing in with ${email}.`}
                            confirmLabel="Cancel the change"
                            cancelLabel="Keep it"
                            processing={cancelling}
                            onConfirm={() =>
                                router.delete(EmailController.destroy.url(), {
                                    preserveScroll: true,
                                    onStart: () => setCancelling(true),
                                    onFinish: () => setCancelling(false),
                                })
                            }
                        />
                    </div>
                </div>
            )}

            <Form
                {...EmailController.store.form()}
                headers={sent.headers}
                options={{ preserveScroll: true }}
                onSubmitComplete={({ reset }) => {
                    // Empty the field only once the request is confirmed.
                    if (sent.confirmed()) {
                        reset();
                    } else {
                        toast.error(NOT_CONFIRMED);
                    }
                }}
                onFinish={() => setSent(submission())}
                className="space-y-8"
            >
                {({ processing, errors }) => (
                    <>
                        <Field
                            label="New email address"
                            hint={
                                pendingEmail
                                    ? 'Asking for another address replaces the change above.'
                                    : undefined
                            }
                            error={errors.email}
                        >
                            <Input
                                type="email"
                                name="email"
                                required
                                autoComplete="email"
                            />
                        </Field>

                        <ActionBar>
                            <Button size="lg" disabled={processing}>
                                Send the link
                            </Button>
                        </ActionBar>
                    </>
                )}
            </Form>
        </>
    );
}
