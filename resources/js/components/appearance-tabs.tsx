import type { LucideIcon } from 'lucide-react';
import { Monitor, Moon, Sun } from 'lucide-react';
import type { HTMLAttributes } from 'react';
import type { Appearance } from '@/hooks/use-appearance';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

const choices: { value: Appearance; icon: LucideIcon; label: string }[] = [
    { value: 'light', icon: Sun, label: 'Light' },
    { value: 'dark', icon: Moon, label: 'Dark' },
    { value: 'system', icon: Monitor, label: 'Same as this computer' },
];

/**
 * Light or dark for the studio, kept in this browser. The public site always
 * shows its own theme.
 */
export default function AppearanceToggleTab({
    className = '',
    ...props
}: HTMLAttributes<HTMLDivElement>) {
    const { appearance, updateAppearance } = useAppearance();

    return (
        <div
            role="group"
            aria-label="Light or dark"
            className={cn('flex flex-wrap gap-3', className)}
            {...props}
        >
            {choices.map(({ value, icon: Icon, label }) => {
                const chosen = appearance === value;

                return (
                    <button
                        key={value}
                        type="button"
                        aria-pressed={chosen}
                        onClick={() => updateAppearance(value)}
                        className={cn(
                            'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border-2 px-5 py-2 text-base font-medium outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
                            chosen
                                ? 'border-foreground bg-accent font-semibold'
                                : 'border-input bg-background hover:bg-accent',
                        )}
                    >
                        <Icon aria-hidden="true" className="size-5" />
                        {label}
                    </button>
                );
            })}
        </div>
    );
}
