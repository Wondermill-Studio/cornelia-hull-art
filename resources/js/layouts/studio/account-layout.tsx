import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { PageHeader } from '@/components/studio';
import { cn } from '@/lib/utils';
import { show as accountEmail } from '@/routes/account-email';
import { edit as appearance } from '@/routes/appearance';
import { edit as passkeys } from '@/routes/passkey';
import { edit as profile } from '@/routes/profile';
import { index as trustedDevices } from '@/routes/trusted-devices';
import { edit as twoFactor } from '@/routes/two-factor';
import { edit as password } from '@/routes/user-password';

/**
 * My account's parts, in plain words. `also` lists the other screens a part
 * owns, so its link stays marked on them.
 */
const sections: { label: string; href: string; also?: string[] }[] = [
    {
        label: 'Name and email address',
        href: profile().url,
        also: [accountEmail().url],
    },
    { label: 'Password', href: password().url },
    { label: 'Authenticator app', href: twoFactor().url },
    { label: 'Passkeys', href: passkeys().url },
    { label: 'Trusted devices', href: trustedDevices().url },
    { label: 'Light or dark', href: appearance().url },
];

/**
 * My account, inside StudioLayout: the section's title, its parts as a
 * list of links (beside the page on a laptop, above it on smaller screens),
 * and the part being shown. Each part's page starts with an h2.
 */
export default function AccountLayout({ children }: { children: ReactNode }) {
    const path = new URL(usePage().url, 'http://localhost').pathname;

    return (
        <>
            <PageHeader
                title="My account"
                description="Your own details, and how you sign in to the studio."
            />

            <div className="flex flex-col gap-8 lg:flex-row lg:gap-12">
                <nav aria-label="My account" className="lg:w-56 lg:shrink-0">
                    <ul className="flex flex-wrap gap-2 lg:flex-col lg:gap-1">
                        {sections.map((section) => {
                            const current =
                                path === section.href ||
                                (section.also ?? []).includes(path);

                            return (
                                <li key={section.href}>
                                    <Link
                                        href={section.href}
                                        aria-current={
                                            current ? 'page' : undefined
                                        }
                                        className={cn(
                                            'flex min-h-11 items-center rounded-lg border border-border px-4 py-2 text-base font-medium outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring lg:border-transparent',
                                            current &&
                                                'border-foreground bg-accent font-semibold lg:border-foreground',
                                        )}
                                    >
                                        {section.label}
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>

                <div className="max-w-2xl min-w-0 flex-1">{children}</div>
            </div>
        </>
    );
}
