import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { siteSettings } from '@/routes/studio';

// A placeholder until this screen is built; the route and its permission
// are real.
export default function SiteSettings() {
    return (
        <>
            <Head title="Site settings" />
            <div className="p-4">
                <Heading
                    title="Site settings"
                    description="Not built yet. The theme, the words on the home page and the contact email will be set here."
                />
            </div>
        </>
    );
}

SiteSettings.layout = {
    breadcrumbs: [
        {
            title: 'Site settings',
            href: siteSettings(),
        },
    ],
};
