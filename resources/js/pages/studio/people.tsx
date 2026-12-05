import { Head } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { EmptyState, PageHeader } from '@/components/studio';

// A placeholder until work package 11 builds this screen; the route and its
// permission are real.
export default function People() {
    return (
        <>
            <Head title="People" />

            <PageHeader title="People" />

            <EmptyState
                icon={Users}
                title="Not ready yet"
                description="Inviting people, choosing what they may do and disabling accounts will happen here."
            />
        </>
    );
}
