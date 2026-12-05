import { usePage } from '@inertiajs/react';
import { themeAsset } from '@/lib/theme';

export function GlassPanel() {
    const { theme } = usePage().props;

    return (
        <div className="relative isolate overflow-hidden rounded-panel">
            <img
                src={themeAsset(theme, 'hero.svg')}
                alt=""
                className="absolute inset-0 -z-10 size-full object-cover"
            />
            <div className="flex items-center justify-between bg-header px-6 py-4 backdrop-blur-header sm:px-10">
                <span className="font-heading text-h4">Cornelia Hull</span>
                <span className="text-small">Header over scenery</span>
            </div>
            <div className="px-4 pt-32 pb-6 sm:px-10 sm:pt-56 sm:pb-10">
                <section className="grid gap-8 rounded-panel border border-glass-border bg-glass p-6 backdrop-blur-glass sm:p-10 lg:grid-cols-12 lg:items-center">
                    <div className="flex flex-col gap-4 lg:col-span-5">
                        <p className="text-caption font-semibold tracking-eyebrow text-eyebrow uppercase">
                            Featured
                        </p>
                        <h3 className="text-h2">Moose in the Morning Mist</h3>
                        <p className="text-body text-muted-foreground">
                            A framed painting of a bull moose calling through
                            the fog at the forest’s edge.
                        </p>
                        <a
                            href="#glass"
                            className="text-body font-semibold text-link underline-offset-4 hover:underline"
                        >
                            View the painting →
                        </a>
                    </div>
                    <ul className="grid grid-cols-2 gap-4 lg:col-span-7">
                        {['Woodland Cascade', 'Autumn below the Summit'].map(
                            (title) => (
                                <li
                                    key={title}
                                    className="flex flex-col gap-3 rounded-tile bg-tile p-4"
                                >
                                    <div className="aspect-[4/3] rounded-tile bg-muted" />
                                    <div className="flex justify-between gap-2">
                                        <span className="font-heading text-h4">
                                            {title}
                                        </span>
                                        <span className="text-small text-muted-foreground">
                                            Painted stone
                                        </span>
                                    </div>
                                </li>
                            ),
                        )}
                    </ul>
                </section>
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
                    src={themeAsset(theme, 'shore.svg')}
                    alt="Shoreline scenery for this theme"
                    className="w-full"
                />
                <figcaption className="text-small text-muted-foreground">
                    shore.svg
                </figcaption>
            </figure>
            <figure className="flex flex-col gap-3">
                <img
                    src={themeAsset(theme, 'cairn.svg')}
                    alt="Stone cairn scenery for this theme"
                    className="w-full"
                />
                <figcaption className="text-small text-muted-foreground">
                    cairn.svg
                </figcaption>
            </figure>
            <figure className="flex flex-col gap-3">
                <div className="flex h-40 flex-col items-center justify-end gap-2 rounded-panel bg-linear-to-b from-scenery via-scenery-deep via-40% to-background pb-6">
                    <span className="text-small font-semibold">
                        Gallery · About · Contact
                    </span>
                    <span className="text-caption">© Cornelia Hull</span>
                </div>
                <figcaption className="text-small text-muted-foreground">
                    Footer tint: from-scenery via-scenery-deep to-background
                </figcaption>
            </figure>
        </div>
    );
}
