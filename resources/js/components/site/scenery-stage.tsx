import { SceneryImage } from '@/components/site/scenery-image';
import { cn } from '@/lib/utils';
import type { ThemeAsset } from '@/types';

export type SceneryStageVariant = 'hero' | 'gallery' | 'shoreline' | 'quiet';

type SceneryStageProps = {
    /**
     * `hero`: Home page hero panorama with gradual bottom fade into the page.
     * `gallery`: Gallery page backdrop (shares hero geometry so Home <-> Gallery
     * transitions stay pixel-continuous).
     * `shoreline`: Full shoreline footer for Home and Gallery.
     * `quiet`: Lower-profile colophon shoreline for content pages.
     */
    variant: SceneryStageVariant;
    /** Load eagerly with high fetch priority (for above-the-fold scenery). */
    priority?: boolean;
    /**
     * For hero/gallery scenery: extend a soft mirrored water-reflection tail
     * 10rem below the hero box so the bottom fade starts at the same vertical
     * position but stretches gradually down behind the Featured / Gallery panel
     * without zooming or altering the hero painting itself.
     */
    extendedFade?: boolean;
    className?: string;
};

const variantClasses: Record<SceneryStageVariant, string> = {
    hero: 'scenery-stage--hero',
    gallery: 'scenery-stage--gallery',
    shoreline: 'scenery-stage--shoreline',
    quiet: 'scenery-stage--quiet',
};

/**
 * Extended + Mist panoramic scenery layer shared by SceneryHero, Gallery and
 * SiteFooter. Renders the theme's 3.21:1 painted panorama edge-to-edge on
 * standard and QHD monitors, and dissolves its outer flanks smoothly into the
 * theme's horizon wash, ambient echo and linen grain on ultrawide displays.
 */
export function SceneryStage({
    variant,
    priority = false,
    extendedFade = false,
    className,
}: SceneryStageProps) {
    const isHero = variant === 'hero' || variant === 'gallery';
    const extended = isHero && extendedFade;
    const file: ThemeAsset = isHero ? 'hero.webp' : 'shore.webp';

    return (
        <div
            aria-hidden="true"
            className={cn(
                'scenery-stage pointer-events-none absolute -z-10 overflow-hidden',
                extended
                    ? 'scenery-stage--extended inset-x-0 top-0 h-[calc(100%+11rem)]'
                    : 'inset-0',
                variantClasses[variant],
                className,
            )}
        >
            <div
                className={cn(
                    'scenery-stage__wash absolute inset-0',
                    isHero ? 'bg-hero-wash' : 'bg-footer-wash',
                )}
            />
            <SceneryImage
                file={file}
                loading={priority ? 'eager' : 'lazy'}
                className={cn(
                    'scenery-stage__ambient absolute -inset-6 h-[calc(100%+3rem)] w-[calc(100%+3rem)] max-w-none object-cover',
                    isHero ? 'object-[center_46%]' : 'object-[center_62%]',
                )}
            />
            <div className="scenery-stage__grain absolute inset-0" />
            <div className="absolute inset-0 flex items-stretch justify-center">
                {isHero ? (
                    <div className="scenery-stage__frame">
                        <div
                            className={cn(
                                'relative w-full',
                                extended ? 'h-[calc(100%-11rem)]' : 'h-full',
                            )}
                        >
                            <SceneryImage
                                file={file}
                                loading={priority ? 'eager' : 'lazy'}
                                fetchPriority={priority ? 'high' : 'auto'}
                                className="scenery-stage__img"
                            />
                        </div>
                        {extended && (
                            <div className="relative -mt-px h-[calc(11rem+1px)] w-full overflow-hidden">
                                {/*
                                 * Exact same height and horizontal scale as the
                                 * primary hero above, flipped vertically so the
                                 * calm water at the painting's base continues
                                 * pixel-for-pixel into the extended alpha mask
                                 * (10rem fade + 1rem transparent safety margin).
                                 */}
                                <div className="absolute inset-x-0 top-0 h-[calc(100cqh-11rem)] w-full -scale-y-100">
                                    <SceneryImage
                                        file={file}
                                        loading={priority ? 'eager' : 'lazy'}
                                        className="scenery-stage__img"
                                    />
                                </div>
                            </div>
                        )}
                    </div>
                ) : (
                    <SceneryImage
                        file={file}
                        loading={priority ? 'eager' : 'lazy'}
                        fetchPriority={priority ? 'high' : 'auto'}
                        className="scenery-stage__img"
                    />
                )}
            </div>

            {variant === 'shoreline' && (
                <>
                    <div className="absolute inset-x-0 -top-0.5 h-[44%] bg-linear-to-b from-background from-10% via-background/72 via-46% to-transparent" />
                    <div className="absolute inset-x-0 bottom-0 h-[48%] bg-linear-to-t from-background/85 via-footer-veil via-52% to-transparent" />
                </>
            )}

            {variant === 'quiet' && (
                <>
                    <div className="absolute inset-x-0 -top-0.5 h-[64%] bg-linear-to-b from-background from-18% via-background/86 via-54% to-transparent" />
                    <div className="absolute inset-x-0 bottom-0 h-[58%] bg-linear-to-t from-background/88 via-footer-veil via-52% to-transparent" />
                </>
            )}
        </div>
    );
}
