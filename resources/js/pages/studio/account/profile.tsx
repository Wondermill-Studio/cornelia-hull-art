import { Form, Head, Link, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import { ActionBar, Field, PageHeader } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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
            <Head title="Name and email" />

            <PageHeader
                level={2}
                title="Name and email"
                description="Your name is shown in the studio. You sign in with your email address."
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

                        <Field label="Email address" error={errors.email}>
                            <Input
                                type="email"
                                defaultValue={auth.user.email}
                                name="email"
                                required
                                autoComplete="username"
                            />
                        </Field>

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
                                Save
                            </Button>
                        </ActionBar>
                    </>
                )}
            </Form>
        </>
    );
}
