import { Head } from '@inertiajs/react';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import { PageHeader } from '@/components/studio';

// The starter kit's passkey flow, unchanged; work package 12 reworks it.
export default function Passkeys(props: ManagePasskeysProps) {
    return (
        <>
            <Head title="Passkeys" />

            <PageHeader
                level={2}
                title="Passkeys"
                description="Sign in with your fingerprint, face or device PIN instead of typing a password."
            />

            {props.canManagePasskeys ? (
                <ManagePasskeys
                    showHeading={false}
                    canManagePasskeys={props.canManagePasskeys}
                    passkeys={props.passkeys}
                />
            ) : (
                <p className="text-base">
                    Passkeys are not switched on for this site.
                </p>
            )}
        </>
    );
}
