import { Form, Head } from '@inertiajs/react';
import { useRef } from 'react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import PasswordInput from '@/components/password-input';
import { ActionBar, Field, PageHeader } from '@/components/studio';
import { Button } from '@/components/ui/button';

export default function Password({ passwordRules }: { passwordRules: string }) {
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    return (
        <>
            <Head title="Password" />

            <PageHeader
                level={2}
                title="Password"
                description="Choose a long password that you do not use anywhere else."
            />

            <Form
                {...SecurityController.update.form()}
                options={{
                    preserveScroll: true,
                }}
                resetOnError={[
                    'password',
                    'password_confirmation',
                    'current_password',
                ]}
                resetOnSuccess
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

                        <Field label="New password" error={errors.password}>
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
