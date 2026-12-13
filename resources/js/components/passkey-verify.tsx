import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import { passkeyProblemInWords } from '@/lib/account';

type Props = {
    routes?: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    label?: string;
    loadingLabel?: string;
    separator?: string;
    /** What she is doing, for the words of a problem. */
    when?: 'sign-in' | 'confirm';
};

export default function PasskeyVerify({
    routes,
    label,
    loadingLabel,
    separator,
    when = 'sign-in',
}: Props = {}) {
    const { verify, isLoading, errorInstance, isSupported } = usePasskeyVerify({
        ...(routes && {
            routes: {
                options: routes.options.url,
                submit: routes.submit.url,
            },
        }),
        onSuccess: (response) => {
            router.visit(response.redirect ?? '/studio');
        },
    });

    if (!isSupported) {
        return null;
    }

    const problem = passkeyProblemInWords(errorInstance, when);

    return (
        <>
            <div className="grid gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="w-full"
                    onClick={verify}
                    disabled={isLoading}
                >
                    {isLoading ? <Spinner /> : <KeyRound className="h-4 w-4" />}
                    {isLoading
                        ? (loadingLabel ?? 'Waiting for your passkey…')
                        : (label ?? 'Sign in with a passkey')}
                </Button>
                {problem && (
                    <InputError message={problem} className="text-center" />
                )}
            </div>

            <div className="relative my-6">
                <div className="absolute inset-0 flex items-center">
                    <Separator className="w-full" />
                </div>
                <div className="relative flex justify-center text-sm">
                    <span className="bg-background px-2 text-muted-foreground">
                        {separator ?? 'Or sign in with your password'}
                    </span>
                </div>
            </div>
        </>
    );
}
