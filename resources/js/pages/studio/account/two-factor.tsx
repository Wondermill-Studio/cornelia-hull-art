import { Head } from '@inertiajs/react';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';
import ManageTwoFactor from '@/components/manage-two-factor';
import { PageHeader } from '@/components/studio';

// The starter kit's two-factor flow, unchanged; work package 12 reworks it.
export default function TwoFactor(props: ManageTwoFactorProps) {
    return (
        <>
            <Head title="Two-factor sign-in" />

            <PageHeader
                level={2}
                title="Two-factor sign-in"
                description="A code from an app on your phone, asked for when you sign in, as well as your password."
            />

            {props.canManageTwoFactor ? (
                <ManageTwoFactor
                    showHeading={false}
                    canManageTwoFactor={props.canManageTwoFactor}
                    requiresConfirmation={props.requiresConfirmation}
                    twoFactorEnabled={props.twoFactorEnabled}
                />
            ) : (
                <p className="text-base">
                    Two-factor sign-in is not switched on for this site.
                </p>
            )}
        </>
    );
}
