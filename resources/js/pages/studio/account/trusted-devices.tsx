import { Head, router } from '@inertiajs/react';
import { MonitorSmartphone } from 'lucide-react';
import { useState } from 'react';
import {
    ConfirmDialog,
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { friendlyDate } from '@/lib/friendly-date';
import { friendlyDay } from '@/lib/account';
import { destroy, destroyAll } from '@/routes/trusted-devices';

type TrustedDevice = {
    id: number;
    label: string;
    trustedAt: string;
    lastUsedAt: string | null;
    expiresAt: string;
    isCurrent: boolean;
};

type Props = {
    devices: TrustedDevice[];
    days: number;
    hasAuthenticatorApp: boolean;
};

/**
 * The computers and phones where she ticked "Trust this device": no code is
 * asked there for 90 days. She can stop trusting one, or all.
 */
export default function TrustedDevices({
    devices,
    days,
    hasAuthenticatorApp,
}: Props) {
    const [processing, setProcessing] = useState(false);
    const options = {
        preserveScroll: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
    };

    return (
        <>
            <Head title="Trusted devices" />

            <PageHeader
                level={2}
                title="Trusted devices"
                description={`Computers and phones where you ticked “Trust this device” when you signed in. There you are not asked for a code for ${days} days. You still type your password.`}
            />

            <div className="space-y-8">
                {devices.length > 0 ? (
                    <ItemList label="Trusted devices">
                        {devices.map((device) => (
                            <ItemListRow
                                key={device.id}
                                title={
                                    <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                        <span className="break-words">
                                            {device.label}
                                        </span>
                                        {device.isCurrent && (
                                            <span
                                                data-test="this-device"
                                                className="rounded-md border border-foreground px-2 py-0.5 text-base font-medium"
                                            >
                                                This device
                                            </span>
                                        )}
                                    </span>
                                }
                                meta={
                                    <span className="block space-y-0.5">
                                        <span className="block">
                                            Trusted{' '}
                                            {friendlyDate(device.trustedAt)}
                                        </span>
                                        <span className="block">
                                            {device.lastUsedAt
                                                ? `Last used ${friendlyDate(device.lastUsedAt)}`
                                                : 'Not used since it was trusted'}
                                        </span>
                                        <span className="block">
                                            Asks for a code again after{' '}
                                            {friendlyDay(device.expiresAt)}
                                        </span>
                                    </span>
                                }
                                aside={
                                    <ConfirmDialog
                                        trigger={
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="lg"
                                                aria-label={`Stop trusting ${device.label}`}
                                            >
                                                Stop trusting…
                                            </Button>
                                        }
                                        title={`Stop trusting ${device.isCurrent ? 'this device' : `“${device.label}”`}?`}
                                        description="Next time anyone signs in there, a code will be asked for. Nobody is signed out now."
                                        confirmLabel="Stop trusting it"
                                        processing={processing}
                                        onConfirm={() =>
                                            router.delete(
                                                destroy.url(device.id),
                                                options,
                                            )
                                        }
                                    />
                                }
                            />
                        ))}
                    </ItemList>
                ) : (
                    <EmptyState
                        level={3}
                        icon={MonitorSmartphone}
                        title="No trusted devices"
                        description={
                            hasAuthenticatorApp
                                ? `When you sign in with a code from your app, you can tick “Trust this device for ${days} days” on your own computer.`
                                : 'Trusting a device saves typing a code from an authenticator app. You sign in with a passkey, which asks for no code.'
                        }
                    />
                )}

                {devices.length > 1 && (
                    <ConfirmDialog
                        trigger={
                            <Button type="button" variant="outline" size="lg">
                                Stop trusting all of them…
                            </Button>
                        }
                        title="Stop trusting every device?"
                        description="Every computer and phone, this one too, will be asked for a code next time. Nobody is signed out now."
                        confirmLabel="Stop trusting all"
                        processing={processing}
                        onConfirm={() =>
                            router.delete(destroyAll.url(), options)
                        }
                    />
                )}
            </div>
        </>
    );
}
