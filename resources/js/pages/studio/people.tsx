import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { people } from '@/routes/studio';

// A placeholder until this screen is built; the route and its permission
// are real.
export default function People() {
    return (
        <>
            <Head title="People" />
            <div className="p-4">
                <Heading
                    title="People"
                    description="Not built yet. Inviting people, choosing their roles and disabling accounts will happen here."
                />
            </div>
        </>
    );
}

People.layout = {
    breadcrumbs: [
        {
            title: 'People',
            href: people(),
        },
    ],
};
