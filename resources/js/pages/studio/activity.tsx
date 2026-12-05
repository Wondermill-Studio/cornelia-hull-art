import { Head } from '@inertiajs/react';
import { History } from 'lucide-react';
import { EmptyState, PageHeader } from '@/components/studio';

// A placeholder until work package 13 builds this screen; the route and its
// permission are real.
export default function Activity() {
    return (
        <>
            <Head title="Activity" />

            <PageHeader title="Activity" />

            <EmptyState
                icon={History}
                title="Not ready yet"
                description="A record of who changed what in the studio will be shown here."
            />
        </>
    );
}
