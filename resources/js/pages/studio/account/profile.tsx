import { Form, Head, Link, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import { ActionBar, Field, PageHeader } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { show as changeEmail } from '@/routes/account-email';
import { send } from '@/routes/verification';

export default function Profile({
    mustVerifyEmail,
    status,
}: {
    mustVerifyEmail: boolean;
    status?: string;
}) {
    const { auth } = usePage().props;

    return (
        <>
            <Head title="Name and email address" />

            <PageHeader
                level={2}
                title="Name and email address"
                description="Your name is shown in the studio and in the activity list."
            />

            <Form
                {...ProfileController.update.form()}
                options={{
                    preserveScroll: true,
                }}
                className="space-y-8"
            >
                {({ processing, errors }) => (
                    <>
                        <Field label="Name" error={errors.name}>
                            <Input
                                defaultValue={auth.user.name}
                                name="name"
                                required
                                autoComplete="name"
                            />
                        </Field>

                        <div className="space-y-2">
                            <p className="text-base font-medium">
                                Email address
                            </p>
                            <p className="text-base" data-test="current-email">
                                You sign in with{' '}
                                <strong className="break-all">
                                    {auth.user.email}
                                </strong>
                                .
                            </p>
                            <Link
                                href={changeEmail()}
                                className="inline-flex min-h-11 items-center text-base text-link underline underline-offset-4"
                            >
                                Change email address
                            </Link>
                        </div>

                        {mustVerifyEmail &&
                            auth.user.email_verified_at === null && (
                                <div className="space-y-2 text-base">
                                    <p>
                                        Your email address has not been
                                        confirmed yet.{' '}
                                        <Link
                                            href={send()}
                                            as="button"
                                            className="cursor-pointer text-link underline underline-offset-4"
                                        >
                                            Send the confirmation email again
                                        </Link>
                                    </p>

                                    {status ===
                                        'verification-link-not-sent' && (
                                        <p
                                            role="status"
                                            className="font-medium"
                                        >
                                            This is a test site that only sends
                                            email to listed addresses, so the
                                            email to {auth.user.email} was not
                                            sent.
                                        </p>
                                    )}

                                    {status === 'verification-link-sent' && (
                                        <p
                                            role="status"
                                            className="font-medium"
                                        >
                                            A new confirmation link has been
                                            sent to your email address.
                                        </p>
                                    )}
                                </div>
                            )}

                        <ActionBar>
                            <Button
                                size="lg"
                                disabled={processing}
                                data-test="update-profile-button"
                            >
                                Save name
                            </Button>
                        </ActionBar>
                    </>
                )}
            </Form>
        </>
    );
}
