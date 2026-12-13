import { usePage } from '@inertiajs/react';
import { ArtworkImage } from '@/components/site/artwork-image';
import { Panel } from '@/components/site/panel';
import { SectionHeading } from '@/components/site/section-heading';
import { SiteHeader } from '@/components/site/site-header';
import { MoreLink } from '@/components/site/site-link';
import {
    placeholderImages,
    sampleSiteName,
} from '@/components/styleguide/sample-content';
import { themeAsset } from '@/lib/theme';

export function GlassOverScenery() {
    const { theme } = usePage().props;
    const { stoneWide, paintingPortrait, stoneTall } = placeholderImages;

    return (
        <div className="relative isolate overflow-hidden rounded-panel">
            <img
                src={themeAsset(theme, 'hero.webp')}
                alt=""
                className="absolute inset-0 -z-10 size-full object-cover object-center"
            />
            <SiteHeader
                siteName={sampleSiteName}
                links={[{ label: 'Gallery', href: '#glass' }]}
                className="relative"
            />
            <div className="px-4 pt-32 pb-6 sm:px-10 sm:pt-56 sm:pb-10">
                <Panel asChild>
                    <section
                        aria-labelledby="glass-sample-title"
                        className="grid gap-8 lg:grid-cols-12 lg:items-center"
                    >
                        <div className="flex flex-col gap-4 lg:col-span-5">
                            <SectionHeading
                                level={3}
                                size={2}
                                id="glass-sample-title"
                                eyebrow="Featured"
                                title="A sample featured piece"
                                lead="Placeholder description of the featured piece."
                            />
                            <MoreLink href="#glass">View the piece</MoreLink>
                        </div>
                        <ul className="grid grid-cols-3 items-end gap-4 sm:gap-7 lg:col-span-7">
                            {[stoneWide, paintingPortrait, stoneTall].map(
                                (image) => (
                                    <li key={image.src}>
                                        <ArtworkImage image={image} />
                                    </li>
                                ),
                            )}
                        </ul>
                    </section>
                </Panel>
            </div>
        </div>
    );
}

export function Scenery() {
    const { theme } = usePage().props;

    return (
        <div className="flex flex-col gap-8">
            <figure className="flex flex-col gap-3">
                <img
                    src={themeAsset(theme, 'hero.webp')}
                    alt="Panoramic hero scenery for this theme"
                    className="w-full rounded-tile"
                />
                <figcaption className="text-small text-muted-foreground">
                    hero.webp (2424 × 756, 3.21:1 Extended + Mist panorama)
                </figcaption>
            </figure>
            <figure className="flex flex-col gap-3">
                <img
                    src={themeAsset(theme, 'shore.webp')}
                    alt="Shoreline scenery for this theme"
                    className="w-full rounded-tile"
                />
                <figcaption className="text-small text-muted-foreground">
                    shore.webp (2424 × 756, 3.21:1 shoreline panorama)
                </figcaption>
            </figure>
            <div className="grid gap-6 sm:grid-cols-2">
                <figure className="flex flex-col gap-3">
                    <div className="h-36 rounded-panel border border-border bg-hero-wash" />
                    <figcaption className="text-small text-muted-foreground">
                        Hero horizon wash: bg-hero-wash (--hero-wash)
                    </figcaption>
                </figure>
                <figure className="flex flex-col gap-3">
                    <div className="flex h-36 flex-col items-center justify-end gap-1.5 rounded-panel border border-border bg-footer-wash pb-5">
                        <span className="text-small font-semibold">
                            Gallery · About · Contact
                        </span>
                        <span className="text-caption">© Cornelia Hull</span>
                    </div>
                    <figcaption className="text-small text-muted-foreground">
                        Footer horizon wash: bg-footer-wash (--footer-wash)
                    </figcaption>
                </figure>
            </div>
        </div>
    );
}
