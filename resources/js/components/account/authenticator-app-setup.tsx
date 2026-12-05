import { useHttp } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { Check, Copy } from 'lucide-react';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useState } from 'react';
import { RecoveryCodes } from '@/components/account/recovery-codes';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { askForPasswordAgain, needsFreshSignIn } from '@/lib/account';
import {
    confirm,
    enable,
    qrCode,
    recoveryCodes,
    secretKey,
} from '@/routes/two-factor';

type Step = 'scan' | 'code' | 'codes';

type Props = {
    /** After she has seen and kept her recovery codes. */
    onDone: () => void;
    /** Shown on the first step, to go back to choosing. */
    onBack?: () => void;
};

const SOMETHING_WENT_WRONG =
    'The set-up could not go on. Please reload the page and try again.';

/**
 * Setting up an authenticator app, one step at a time: scan the square,
 * type the code it shows, keep the recovery codes.
 */
export function AuthenticatorAppSetup({ onDone, onBack }: Props) {
    const [step, setStep] = useState<Step>('scan');
    const [qrSvg, setQrSvg] = useState<string | null>(null);
    const [key, setKey] = useState<string | null>(null);
    const [codes, setCodes] = useState<string[]>([]);
    const [kept, setKept] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [copied, copy] = useClipboard();

    const fetcher = useHttp();
    const form = useHttp({ code: '' });

    const fail = useCallback((error: unknown) => {
        if (needsFreshSignIn(error)) {
            askForPasswordAgain();

            return;
        }

        setProblem(SOMETHING_WENT_WRONG);
    }, []);

    useEffect(() => {
        let cancelled = false;

        const start = async () => {
            try {
                await fetcher.submit(enable());
                const [qr, secret] = await Promise.all([
                    fetcher.submit(qrCode()) as Promise<{ svg: string }>,
                    fetcher.submit(secretKey()) as Promise<{
                        secretKey: string;
                    }>,
                ]);

                if (!cancelled) {
                    setQrSvg(qr.svg);
                    setKey(secret.secretKey);
                }
            } catch (error) {
                if (!cancelled) {
                    fail(error);
                }
            }
        };

        void start();

        return () => {
            cancelled = true;
        };
        // Once, when the set-up opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const submitCode = async (event: FormEvent) => {
        event.preventDefault();

        try {
            let wrong = false;
            await form.submit(confirm(), {
                onError: () => {
                    wrong = true;
                },
            });

            // A wrong code: the form shows why, and she tries again.
            if (wrong) {
                form.setData('code', '');

                return;
            }

            const shown = (await fetcher.submit(recoveryCodes())) as string[];
            setCodes(shown);
            setStep('codes');
        } catch (error) {
            fail(error);
        }
    };

    if (problem) {
        return (
            <p role="alert" className="text-base text-destructive">
                {problem}
            </p>
        );
    }

    if (step === 'scan') {
        return (
            <div className="space-y-6">
                <ol className="list-decimal space-y-3 pl-6 text-base">
                    <li>
                        On your phone, open an authenticator app, such as Google
                        Authenticator or Microsoft Authenticator, and choose to
                        add an account. If you do not have one yet, install it
                        from your phone’s app store first.
                    </li>
                    <li>
                        Point the phone’s camera at the square below. The app
                        then adds the studio to its list.
                    </li>
                </ol>

                <div className="flex justify-center">
                    <div className="flex size-64 items-center justify-center rounded-xl border border-border bg-qr p-4">
                        {qrSvg ? (
                            <div
                                role="img"
                                aria-label="A square code for the authenticator app to scan"
                                className="size-full [&_svg]:size-full"
                                dangerouslySetInnerHTML={{ __html: qrSvg }}
                            />
                        ) : (
                            <Spinner />
                        )}
                    </div>
                </div>

                <div className="space-y-2">
                    <p className="text-base">
                        If the phone cannot read the square, choose to enter a
                        set-up key in the app, and type this one:
                    </p>
                    <div className="flex items-stretch overflow-hidden rounded-lg border border-input">
                        <code
                            data-test="setup-key"
                            className="flex-1 bg-muted px-3 py-2 font-mono text-base break-all select-all"
                        >
                            {key ?? '…'}
                        </code>
                        <Button
                            type="button"
                            variant="ghost"
                            className="h-auto rounded-none border-l border-input"
                            disabled={!key}
                            onClick={() => key && void copy(key)}
                        >
                            {copied && copied === key ? (
                                <Check aria-hidden="true" />
                            ) : (
                                <Copy aria-hidden="true" />
                            )}
                            <span>
                                {copied && copied === key ? 'Copied' : 'Copy'}
                            </span>
                        </Button>
                    </div>
                </div>

                <div className="flex flex-wrap gap-3">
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
                    <Button
                        type="button"
                        size="lg"
                        disabled={!qrSvg}
                        onClick={() => setStep('code')}
                    >
                        Next
                    </Button>
                </div>
            </div>
        );
    }

    if (step === 'code') {
        return (
            <form onSubmit={submitCode} className="space-y-6">
                <div className="space-y-3">
                    <Label htmlFor="setup-code" className="text-base">
                        Type the 6-digit code the app shows now
                    </Label>
                    <p
                        id="setup-code-hint"
                        className="text-base text-muted-foreground"
                    >
                        The code changes every 30 seconds. If it changes while
                        you type, type the new one.
                    </p>
                    <InputOTP
                        id="setup-code"
                        name="code"
                        maxLength={OTP_MAX_LENGTH}
                        value={form.data.code}
                        onChange={(value) => form.setData('code', value)}
                        disabled={form.processing}
                        pattern={REGEXP_ONLY_DIGITS}
                        aria-describedby="setup-code-hint"
                        autoFocus
                    >
                        <InputOTPGroup>
                            {Array.from(
                                { length: OTP_MAX_LENGTH },
                                (_, index) => (
                                    <InputOTPSlot key={index} index={index} />
                                ),
                            )}
                        </InputOTPGroup>
                    </InputOTP>
                    <InputError message={form.errors.code} />
                </div>

                <div className="flex flex-wrap gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        disabled={form.processing}
                        onClick={() => {
                            form.resetAndClearErrors();
                            setStep('scan');
                        }}
                    >
                        Back
                    </Button>
                    <Button
                        type="submit"
                        size="lg"
                        disabled={
                            form.processing ||
                            form.data.code.length < OTP_MAX_LENGTH
                        }
                    >
                        {form.processing && <Spinner />}
                        Check the code
                    </Button>
                </div>
            </form>
        );
    }

    return (
        <div className="space-y-6">
            <div className="space-y-2 text-base">
                <p className="font-semibold">
                    The app is set up. Now keep these recovery codes.
                </p>
                <p>
                    Recovery codes are spare codes for the day you cannot use
                    your phone: each one lets you sign in once instead of the
                    code from the app. Print them or write them down, and keep
                    them with your important papers. You will not see them
                    again.
                </p>
            </div>

            <RecoveryCodes codes={codes} />

            <div className="flex items-start gap-3">
                <Checkbox
                    id="codes-kept"
                    checked={kept}
                    onCheckedChange={(value) => setKept(value === true)}
                    className="mt-1"
                />
                <Label htmlFor="codes-kept" className="text-base font-normal">
                    I have kept my recovery codes somewhere safe
                </Label>
            </div>

            <Button type="button" size="lg" disabled={!kept} onClick={onDone}>
                Finish
            </Button>
        </div>
    );
}
