import { Head } from '@inertiajs/react';
import AppearanceTabs from '@/components/appearance-tabs';
import { PageHeader } from '@/components/studio';

export default function Appearance() {
    return (
        <>
            <Head title="Light or dark" />

            <PageHeader
                level={2}
                title="Light or dark"
                description="How the studio looks on this computer. It changes straight away. The public site always keeps its own look."
            />

            <AppearanceTabs />
        </>
    );
}
