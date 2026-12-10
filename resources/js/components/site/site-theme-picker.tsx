import { focusRing } from '@/components/site/site-link';
import { cn } from '@/lib/utils';
import type { SiteThemeOption } from '@/types';

type SiteThemePickerProps = {
    themes: readonly SiteThemeOption[];
    /** Slug of the theme currently shown. */
    active: string;
    onSelect: (slug: string) => void;
    className?: string;
};

/**
 * Compact horizontal pill of coloured theme dots shown at the right end of the
 * public footer. Each dot takes its colour from config/site.php (`swatch`),
 * with a crisp ring around the active theme.
 */
export function SiteThemePicker({
    themes,
    active,
    onSelect,
    className,
}: SiteThemePickerProps) {
    if (themes.length < 2) {
        return null;
    }

    return (
        <div
            role="group"
            aria-label="Site theme"
            data-slot="site-theme-picker"
            className={cn(
                'inline-flex items-center gap-0.5 rounded-full border border-border/80 bg-card/85 px-1.5 py-1 backdrop-blur-xs text-shadow-none',
                className,
            )}
        >
            {themes.map((option) => {
                const selected = option.slug === active;

                return (
                    <button
                        key={option.slug}
                        type="button"
                        aria-label={option.name}
                        aria-pressed={selected}
                        title={option.name}
                        onClick={() => onSelect(option.slug)}
                        className={cn(
                            'group inline-flex size-6 cursor-pointer items-center justify-center rounded-full transition-colors duration-fast hover:bg-accent/70',
                            focusRing,
                        )}
                    >
                        <span
                            aria-hidden="true"
                            style={{ backgroundColor: option.swatch }}
                            className={cn(
                                'block size-3.5 rounded-full border border-foreground/25 transition-transform duration-fast motion-safe:group-hover:scale-110',
                                selected &&
                                    'ring-2 ring-foreground ring-offset-2 ring-offset-card',
                            )}
                        />
                    </button>
                );
            })}
        </div>
    );
}
