import { usePasskeyRegister } from '@laravel/passkeys/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { Field } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    askForPasswordAgain,
    needsFreshSignIn,
    passkeyProblemInWords,
    thisBrowserName,
} from '@/lib/account';

type Props = {
    onDone: () => void;
    /** Shown beside the main button, to go back to choosing. */
    onBack?: () => void;
    /** Words on the main button. */
    label?: string;
};

/**
 * Makes a passkey on this computer: the browser asks for her fingerprint,
 * face or PIN, the same one that unlocks the computer. Where the browser
 * cannot make passkeys it says so plainly instead.
 */
export function PasskeySetup({
    onDone,
    onBack,
    label = 'Make a passkey',
}: Props) {
    const [name, setName] = useState(thisBrowserName);
    const { register, isLoading, errorInstance, isSupported } =
        usePasskeyRegister({
            onSuccess: onDone,
            onError: (problem) => {
                if (needsFreshSignIn(problem)) {
                    askForPasswordAgain();
                }
            },
        });

    if (!isSupported) {
        return (
            <div className="space-y-4">
                <p role="status" className="text-base">
                    This browser cannot make passkeys. Use an authenticator app
                    instead, or try again in an up-to-date browser such as Edge,
                    Chrome, Safari or Firefox.
                </p>
                {onBack && (
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        onClick={onBack}
                    >
                        Back
                    </Button>
                )}
            </div>
        );
    }

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        if (name.trim() !== '') {
            await register(name.trim());
        }
    };

    return (
        <form onSubmit={submit} className="space-y-6">
            <p className="text-base">
                A passkey lets this computer confirm it is you, so you do not
                need a code. When you press the button, your computer opens a
                window of its own and asks for your fingerprint, your face or
                your PIN: the one you use to unlock this computer. Do what that
                window asks. From then on, that is how you sign in here.
            </p>

            <Field
                label="A name for this passkey"
                hint="So you can tell it apart later. The name we suggest is fine."
                error={
                    passkeyProblemInWords(errorInstance, 'make') ?? undefined
                }
            >
                <Input
                    name="passkey-name"
                    value={name}
                    maxLength={255}
                    onChange={(event) => setName(event.target.value)}
                    required
                />
            </Field>

            <div className="flex flex-wrap gap-3">
                {onBack && (
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        disabled={isLoading}
                        onClick={onBack}
                    >
                        Back
                    </Button>
                )}
                <Button
                    type="submit"
                    size="lg"
                    disabled={isLoading || name.trim() === ''}
                >
                    {isLoading && <Spinner />}
                    {label}
                </Button>
            </div>
        </form>
    );
}
