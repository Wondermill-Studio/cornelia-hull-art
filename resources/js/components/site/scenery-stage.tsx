import { SceneryImage } from '@/components/site/scenery-image';
import { cn } from '@/lib/utils';
import type { ThemeAsset } from '@/types';

export type SceneryStageVariant = 'hero' | 'gallery' | 'shoreline' | 'quiet';

type SceneryStageProps = {
    /**
     * `hero`: Home page hero panorama with bottom fade into the page.
     * `gallery`: Gallery page backdrop framing the rising frosted glass panel.
     * `shoreline`: Full shoreline footer for Home and Gallery.
     * `quiet`: Lower-profile colophon shoreline for content pages.
     */
    variant: SceneryStageVariant;
    /** Load eagerly with high fetch priority (for above-the-fold scenery). */
    priority?: boolean;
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
    className,
}: SceneryStageProps) {
    const isHero = variant === 'hero' || variant === 'gallery';
    const file: ThemeAsset = isHero ? 'hero.webp' : 'shore.webp';

    return (
        <div
            aria-hidden="true"
            className={cn(
                'scenery-stage pointer-events-none absolute inset-0 -z-10 overflow-hidden',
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
                <SceneryImage
                    file={file}
                    loading={priority ? 'eager' : 'lazy'}
                    fetchPriority={priority ? 'high' : 'auto'}
                    className="scenery-stage__img"
                />
            </div>

            {variant === 'hero' && (
                <div className="absolute inset-x-0 -bottom-0.5 h-60 bg-linear-to-b from-transparent via-background/58 via-48% to-background to-84%" />
            )}

            {variant === 'gallery' && (
                <div className="absolute inset-x-0 -bottom-0.5 h-2/3 bg-linear-to-b from-transparent via-background/68 via-55% to-background to-92%" />
            )}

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
