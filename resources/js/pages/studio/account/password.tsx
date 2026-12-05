import { Form, Head } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import PasswordInput from '@/components/password-input';
import { ActionBar, Field, PageHeader } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { passwordHint } from '@/lib/account';
import { NOT_CONFIRMED, submission } from '@/lib/submission';

export default function Password({ passwordRules }: { passwordRules: string }) {
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);
    // A new id for each change (lib/submission.ts).
    const [sent, setSent] = useState(submission);

    return (
        <>
            <Head title="Password" />

            <PageHeader
                level={2}
                title="Password"
                description="Choose a password that you do not use anywhere else. Changing it signs you out on every other computer and phone."
            />

            <Form
                {...SecurityController.update.form()}
                headers={sent.headers}
                options={{
                    preserveScroll: true,
                }}
                resetOnError={[
                    'password',
                    'password_confirmation',
                    'current_password',
                ]}
                onSubmitComplete={({ reset }) => {
                    // Empty the fields only once the change is confirmed.
                    if (sent.confirmed()) {
                        reset();
                    } else {
                        toast.error(NOT_CONFIRMED);
                    }
                }}
                onFinish={() => setSent(submission())}
                onError={(errors) => {
                    if (errors.password) {
                        passwordInput.current?.focus();
                    }

                    if (errors.current_password) {
                        currentPasswordInput.current?.focus();
                    }
                }}
                className="space-y-8"
            >
                {({ errors, processing }) => (
                    <>
                        <Field
                            label="Current password"
                            error={errors.current_password}
                        >
                            <PasswordInput
                                ref={currentPasswordInput}
                                name="current_password"
                                autoComplete="current-password"
                            />
                        </Field>

                        <Field
                            label="New password"
                            hint={passwordHint(passwordRules)}
                            error={errors.password}
                        >
                            <PasswordInput
                                ref={passwordInput}
                                name="password"
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                            />
                        </Field>

                        <Field
                            label="New password again"
                            hint="Type it a second time, to be sure."
                            error={errors.password_confirmation}
                        >
                            <PasswordInput
                                name="password_confirmation"
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                            />
                        </Field>

                        <ActionBar>
                            <Button
                                size="lg"
                                disabled={processing}
                                data-test="update-password-button"
                            >
                                Change password
                            </Button>
                        </ActionBar>
                    </>
                )}
            </Form>
        </>
    );
}
