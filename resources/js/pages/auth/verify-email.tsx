// Components
import { Form, Head, usePage } from '@inertiajs/react';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    const { auth } = usePage().props;

    return (
        <>
            <Head title="Confirm your email address" />

            {status === 'verification-link-not-sent' && (
                <div
                    role="status"
                    className="mb-4 text-center text-base font-medium text-foreground"
                >
                    This is a test site that only sends email to listed
                    addresses, so the email to {auth.user.email} was not sent.
                </div>
            )}

            {status === 'verification-link-sent' && (
                <div
                    role="status"
                    className="mb-4 text-center text-base font-medium text-foreground"
                >
                    We have sent a new link to your email address.
                </div>
            )}

            <Form {...send.form()} className="space-y-6 text-center">
                {({ processing }) => (
                    <>
                        <Button disabled={processing} variant="secondary">
                            {processing && <Spinner />}
                            Send the email again
                        </Button>

                        <TextLink
                            href={logout()}
                            className="mx-auto block text-sm"
                        >
                            Sign out
                        </TextLink>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    title: 'Confirm your email address',
    description:
        'We have emailed you a link. Open it to confirm that this is your email address.',
};
