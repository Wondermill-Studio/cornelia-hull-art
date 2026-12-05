import { Head } from '@inertiajs/react';
import { SlidersHorizontal } from 'lucide-react';
import { EmptyState, PageHeader } from '@/components/studio';

// A placeholder until work package 10 builds this screen; the route and its
// permission are real.
export default function SiteSettings() {
    return (
        <>
            <Head title="Site settings" />

            <PageHeader title="Site settings" />

            <EmptyState
                icon={SlidersHorizontal}
                title="Not ready yet"
                description="The theme, the words on the home page and the contact email will be set here."
            />
        </>
    );
}
