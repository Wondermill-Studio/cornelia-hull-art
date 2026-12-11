import {
    CircleAlert,
    CircleCheck,
    ExternalLink,
    Moon,
    Sun,
} from 'lucide-react';
import { useId } from 'react';
import { cn } from '@/lib/utils';
import { home as styleguideHome } from '@/routes/styleguide';
import type { ThemeChoice } from '@/types';

export type ThemePickerProps = {
    themes: ThemeChoice[];
    /** The look she has chosen on this screen (not necessarily saved). */
    value: string;
    onChange: (slug: string) => void;
    /** The look the site shows now. */
    saved: string;
    /**
     * Whether "See it on the site" can be offered: it opens the sample home
     * page with the look, which exists only outside production.
     */
    canPreview: boolean;
    error?: string;
};

/**
 * The looks for the site as large labelled choices, each with a picture of
 * its scenery. Choosing one changes nothing on the site until she presses
 * Save. A real group of radio buttons: arrow keys move between them.
 */
export function ThemePicker({
    themes,
    value,
    onChange,
    saved,
    canPreview,
    error,
}: ThemePickerProps) {
    const name = useId();
    const hintId = `${name}-hint`;
    const errorId = `${name}-error`;

    return (
        <fieldset
            id="site-look"
            data-slot="theme-picker"
            aria-describedby={[error ? errorId : null, hintId]
                .filter(Boolean)
                .join(' ')}
            className="grid gap-4"
        >
            <legend className="text-lg font-semibold">
                Choose the default look of your site
            </legend>
            <p id={hintId} className="text-base text-muted-foreground">
                The look new visitors see first. Visitors can still switch looks
                on your site. Nothing changes until you press “Save changes”.
            </p>
            <p
                data-slot="theme-try-first"
                className="text-base text-muted-foreground"
            >
                To try a look before you choose it,{' '}
                <a
                    href="/"
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex items-center gap-1.5 rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                >
                    open your site
                    <ExternalLink aria-hidden="true" className="size-4" />
                    <span className="sr-only">(opens in a new tab)</span>
                </a>{' '}
                and press the coloured dot at the foot of any page. It changes
                the look for you alone, in this browser. Visitors see nothing
                different until you save a new default here.
            </p>

            {error && (
                <p
                    id={errorId}
                    className="flex items-start gap-2 text-base font-medium text-destructive-foreground"
                >
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{error}</span>
                </p>
            )}

            <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                {themes.map((theme) => {
                    const SchemeIcon = theme.scheme === 'dark' ? Moon : Sun;

                    return (
                        <div key={theme.slug} className="flex flex-col gap-3">
                            <label
                                className={cn(
                                    'group flex flex-1 cursor-pointer flex-col overflow-hidden rounded-xl border-2 border-border bg-card text-card-foreground transition-colors',
                                    'hover:border-input has-checked:border-primary has-checked:bg-accent has-focus-visible:ring-[3px] has-focus-visible:ring-ring',
                                )}
                            >
                                <input
                                    type="radio"
                                    name={name}
                                    value={theme.slug}
                                    checked={value === theme.slug}
                                    onChange={() => onChange(theme.slug)}
                                    className="peer sr-only"
                                />
                                <div
                                    className="aspect-video w-full overflow-hidden"
                                    style={{
                                        backgroundColor: theme.background,
                                    }}
                                >
                                    <img
                                        src={theme.picture}
                                        alt=""
                                        loading="lazy"
                                        className="size-full object-cover object-center"
                                    />
                                </div>
                                <div className="flex flex-1 flex-col gap-2 p-4">
                                    <span className="flex items-start justify-between gap-3">
                                        <span className="text-lg leading-snug font-semibold">
                                            {theme.name}
                                        </span>
                                        <span
                                            aria-hidden="true"
                                            className="hidden shrink-0 items-center gap-1 rounded-full bg-primary px-2.5 py-1 text-sm font-medium text-primary-foreground group-has-checked:inline-flex"
                                        >
                                            <CircleCheck className="size-4" />
                                            Chosen
                                        </span>
                                    </span>
                                    <span className="flex items-center gap-1.5 text-base text-muted-foreground">
                                        <SchemeIcon
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        {theme.scheme === 'dark'
                                            ? 'A dark look'
                                            : 'A light look'}
                                    </span>
                                    <span className="text-base">
                                        {theme.description}
                                    </span>
                                    <span className="mt-auto pt-1 text-base text-muted-foreground">
                                        Headline: “{theme.headline}”
                                    </span>
                                    {saved === theme.slug && (
                                        <span className="text-base font-semibold">
                                            Default on your site now
                                        </span>
                                    )}
                                </div>
                            </label>

                            {canPreview && (
                                <a
                                    href={styleguideHome.url({
                                        query: { theme: theme.slug },
                                    })}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center gap-2 self-start rounded-sm text-base font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                                >
                                    See it on the site
                                    <ExternalLink
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    <span className="sr-only">
                                        with the {theme.name} look (opens in a
                                        new tab)
                                    </span>
                                </a>
                            )}
                        </div>
                    );
                })}
            </div>

            {canPreview ? (
                <p className="text-base text-muted-foreground">
                    “See it on the site” opens a sample home page in a new tab.
                    It shows the look with sample words, not yours.
                </p>
            ) : (
                <p className="text-base text-muted-foreground">
                    After you press “Save changes”, new visitors will see this
                    look by default.
                </p>
            )}
        </fieldset>
    );
}
