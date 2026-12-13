import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import PasskeyVerify from '@/components/passkey-verify';

type Props = {
    status?: string;
    canResetPassword: boolean;
};

export default function Login({ status, canResetPassword }: Props) {
    return (
        <>
            <Head title="Sign in" />

            {/* Said first, where it is seen on arriving (from a set-up
                link, after a new password), not under the button. */}
            {status && (
                <div
                    role="status"
                    data-test="arrival-message"
                    className="rounded-lg border border-border bg-muted px-4 py-3 text-center text-base font-medium text-foreground"
                >
                    {status}
                </div>
            )}

            <PasskeyVerify />

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    required
                                    autoFocus
                                    autoComplete="email"
                                />
                                <InputError message={errors.email} />
                            </div>

                            {/* The link stands beside the label but
                                comes after the field in the page, so Tab
                                goes from Email straight to Password, then
                                "Show password", the link and Sign in. No
                                tab order is set by number. */}
                            <div className="grid grid-cols-[1fr_auto] items-center gap-2">
                                <Label htmlFor="password">Password</Label>
                                <div className="col-span-2 row-start-2">
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        required
                                        autoComplete="current-password"
                                    />
                                </div>
                                {canResetPassword && (
                                    <TextLink
                                        href={request()}
                                        className="col-start-2 row-start-1 text-sm"
                                    >
                                        Forgot your password?
                                    </TextLink>
                                )}
                                <div className="col-span-2 empty:hidden">
                                    <InputError message={errors.password} />
                                </div>
                            </div>

                            <Button
                                type="submit"
                                className="mt-4 w-full"
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                Sign in
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}

Login.layout = {
    title: 'Sign in to the studio',
    description: '',
};
