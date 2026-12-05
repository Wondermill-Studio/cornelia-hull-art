import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { activity } from '@/routes/studio';

// A placeholder until this screen is built; the route and its permission
// are real.
export default function Activity() {
    return (
        <>
            <Head title="Activity" />
            <div className="p-4">
                <Heading
                    title="Activity"
                    description="Not built yet. A record of who changed what in the studio will be shown here."
                />
            </div>
        </>
    );
}

Activity.layout = {
    breadcrumbs: [
        {
            title: 'Activity',
            href: activity(),
        },
    ],
};
