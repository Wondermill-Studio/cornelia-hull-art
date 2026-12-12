import { Head } from '@inertiajs/react';
import { MoreLink } from '@/components/site/site-link';
import { styleguideSections } from '@/components/styleguide/sections';
import { cn } from '@/lib/utils';
import { useOwnPage } from '@/motion';
import { styleguide } from '@/routes';
import { home as styleguideHome } from '@/routes/styleguide';
import type { ThemeScheme } from '@/types';

type ThemeOption = {
    slug: string;
    name: string;
    scheme: ThemeScheme;
    description: string;
    /** "Lora and Mulish": named here, not in the studio. */
    typefaces: string;
};

export default function Styleguide({ themes }: { themes: ThemeOption[] }) {
    const { theme } = useOwnPage().props;
    const current = themes.find((option) => option.slug === theme.slug);

    return (
        <>
            <Head title={`Styleguide · ${theme.name}`} />
            <div className="mx-auto flex max-w-6xl flex-col gap-16 px-6 py-12 sm:px-10 lg:py-16">
                <header className="flex flex-col gap-6">
                    <p className="text-caption font-semibold tracking-eyebrow text-eyebrow uppercase">
                        Styleguide · not available in production
                    </p>
                    <h1 className="text-h1">{theme.name}</h1>
                    {current && (
                        <p className="max-w-2xl text-body text-muted-foreground">
                            {current.description} Set in {current.typefaces}. A{' '}
                            {current.scheme} theme.
                        </p>
                    )}
                    {/* Plain links: a theme change reloads the whole page. */}
                    <nav aria-label="Themes" className="flex flex-wrap gap-2.5">
                        {themes.map((option) => (
                            <a
                                key={option.slug}
                                href={styleguide.url({
                                    query: { theme: option.slug },
                                })}
                                aria-current={
                                    option.slug === theme.slug
                                        ? 'page'
                                        : undefined
                                }
                                className={cn(
                                    'rounded-full px-4.5 py-2.5 text-small font-semibold',
                                    option.slug === theme.slug
                                        ? 'bg-primary text-primary-foreground'
                                        : 'bg-secondary text-secondary-foreground hover:underline',
                                )}
                            >
                                {option.name}
                            </a>
                        ))}
                    </nav>
                    <MoreLink
                        href={styleguideHome.url({
                            query: { theme: theme.slug },
                        })}
                    >
                        See the home page layout in this theme
                    </MoreLink>
                    <nav aria-label="Sections">
                        <ul className="flex flex-wrap gap-x-6 gap-y-2 text-small">
                            {styleguideSections.map((section) => (
                                <li key={section.id}>
                                    <a
                                        href={`#${section.id}`}
                                        className="font-semibold text-link underline-offset-4 hover:underline"
                                    >
                                        {section.title}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </nav>
                </header>

                {styleguideSections.map(
                    ({ id, title, description, component: Section }) => (
                        <section
                            key={id}
                            id={id}
                            aria-labelledby={`${id}-title`}
                            className="flex scroll-mt-8 flex-col gap-8 border-t pt-10"
                        >
                            <div className="flex flex-col gap-2">
                                <h2 id={`${id}-title`} className="text-h2">
                                    {title}
                                </h2>
                                {description && (
                                    <p className="text-body text-muted-foreground">
                                        {description}
                                    </p>
                                )}
                            </div>
                            <Section />
                        </section>
                    ),
                )}
            </div>
        </>
    );
}
