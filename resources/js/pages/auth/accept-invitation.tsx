import { Form, Head } from '@inertiajs/react';
import PasswordInput from '@/components/password-input';
import { Field } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { accept } from '@/routes/invitation';

type Props = {
    name: string;
    email: string;
    /** The role in words: "Editor". */
    role: string;
    inviter: string | null;
    /** When the link stops working, in words. */
    expiresAt: string;
    passwordRules: string;
};

/**
 * "Choose your password": the page an invitation link opens. The name and
 * address come from the invitation and cannot be changed here; only the
 * password is sent. Next comes setting up the second step of signing in.
 */
export default function AcceptInvitation({
    name,
    email,
    role,
    inviter,
    expiresAt,
    passwordRules,
}: Props) {
    return (
        <>
            <Head title="Choose your password" />

            <div className="space-y-6 text-base">
                <dl
                    className="grid gap-3 rounded-xl border border-border bg-card p-4 text-card-foreground"
                    data-test="invitation-details"
                >
                    <div>
                        <dt className="text-sm text-muted-foreground">Name</dt>
                        <dd className="font-semibold break-words">{name}</dd>
                    </div>
                    <div>
                        <dt className="text-sm text-muted-foreground">
                            Email address
                        </dt>
                        <dd className="font-semibold break-all">{email}</dd>
                    </div>
                    <div>
                        <dt className="text-sm text-muted-foreground">
                            Invited as
                        </dt>
                        <dd className="font-semibold">
                            {role}
                            {inviter && (
                                <span className="font-normal text-muted-foreground">
                                    {' '}
                                    by {inviter}
                                </span>
                            )}
                        </dd>
                    </div>
                </dl>

                <p className="text-muted-foreground">
                    This page works until {expiresAt}.
                </p>

                <Form
                    {...accept.form()}
                    resetOnError={['password', 'password_confirmation']}
                    className="grid gap-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field
                                label="Choose a password"
                                hint="You will type it each time you sign in."
                                error={errors.password}
                            >
                                <PasswordInput
                                    name="password"
                                    autoComplete="new-password"
                                    autoFocus
                                    passwordrules={passwordRules}
                                />
                            </Field>

                            <Field
                                label="Type the same password again"
                                error={errors.password_confirmation}
                            >
                                <PasswordInput
                                    name="password_confirmation"
                                    autoComplete="new-password"
                                    passwordrules={passwordRules}
                                />
                            </Field>

                            <Button
                                type="submit"
                                size="lg"
                                className="w-full text-base"
                                disabled={processing}
                            >
                                {processing && <Spinner />}
                                Save my password and continue
                            </Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

AcceptInvitation.layout = {
    title: 'Choose your password',
    description:
        'Welcome to the studio. Choose a password, then set up a second step for signing in.',
};
