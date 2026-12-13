import { Link } from '@inertiajs/react';
import * as Menu from '@radix-ui/react-dropdown-menu';
import { CheckIcon } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

export type FilterMenuOption = {
    value: string;
    label: string;
    /** Shown after the label: how many there are with this choice. */
    count?: number;
    /** The address of the list with this choice made. */
    href: string;
};

type FilterMenuLinkProps = {
    href: string;
    className?: string;
    children?: ReactNode;
};

type FilterMenuProps = {
    /** What is filtered, e.g. "Collection": the menu's heading and the button's name. */
    label: string;
    icon: LucideIcon;
    options: FilterMenuOption[];
    /** The chosen option's value. */
    value: string;
    /** The value that means "no filter". */
    allValue?: string;
    /**
     * How a choice's link is drawn. Inertia's Link by default; the public
     * site gives its own (SiteLink).
     */
    link?: ComponentType<FilterMenuLinkProps>;
    /** `site`: 44px targets and the site's type steps. `studio`: the studio's compact controls. */
    size?: 'site' | 'studio';
    /** Which edge of the button the menu lines up with. */
    align?: 'start' | 'end';
    className?: string;
};

/**
 * One filter of a list as a compact icon button that opens a menu of
 * choices. Every choice is a link with a real address, so choosing one is
 * an ordinary visit and the filtered list can be shared and gone back to.
 *
 * The button is named for what it filters and what is chosen ("Collection:
 * Stones"), says the same in a tooltip, and when a filter is on it is
 * filled and shows the choice beside the icon. The menu is Radix's: arrow
 * keys, Home, End, typing a name, Enter to choose, Escape to close.
 *
 * Shared by the gallery and the studio's Artwork list; colours are tokens
 * only, so it takes the look of wherever it is.
 */
export function FilterMenu({
    label,
    icon: Icon,
    options,
    value,
    allValue = 'all',
    link: LinkComponent = Link,
    size = 'site',
    align = 'start',
    className,
}: FilterMenuProps) {
    const chosen = options.find((option) => option.value === value);
    const active = chosen !== undefined && chosen.value !== allValue;
    const name = `${label}: ${chosen?.label ?? 'All'}`;
    const site = size === 'site';

    return (
        // Not modal: the page behind stays as it is (no scroll lock, nothing
        // hidden from assistive technology), another filter's button can
        // be pressed while this menu is open, and pressing anywhere else
        // or Escape still closes it.
        <DropdownMenu modal={false}>
            <TooltipProvider delayDuration={300}>
                <Tooltip>
                    <TooltipTrigger asChild>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                aria-label={name}
                                data-filter={label.toLowerCase()}
                                data-active={active || undefined}
                                className={cn(
                                    'inline-flex cursor-pointer items-center justify-center gap-1.5 rounded-full font-semibold whitespace-nowrap transition-colors',
                                    'outline-offset-2 focus-visible:outline-2 focus-visible:outline-ring',
                                    site
                                        ? 'min-h-11 min-w-11 px-3 text-small'
                                        : 'min-h-9 min-w-9 px-2.5 text-sm',
                                    active
                                        ? 'bg-primary text-primary-foreground'
                                        : 'bg-secondary text-secondary-foreground hover:bg-accent hover:text-accent-foreground',
                                    className,
                                )}
                            >
                                <Icon
                                    aria-hidden="true"
                                    className={site ? 'size-5' : 'size-4'}
                                />
                                {active && (
                                    <span className="max-w-40 truncate pr-1">
                                        {chosen.label}
                                    </span>
                                )}
                            </button>
                        </DropdownMenuTrigger>
                    </TooltipTrigger>
                    <TooltipContent>{name}</TooltipContent>
                </Tooltip>
            </TooltipProvider>
            <DropdownMenuContent
                align={align}
                className={cn('min-w-48', site && 'rounded-tile p-1.5')}
            >
                <DropdownMenuLabel
                    className={cn(
                        'text-muted-foreground',
                        site ? 'text-caption tracking-caps uppercase' : '',
                    )}
                >
                    {label}
                </DropdownMenuLabel>
                <Menu.RadioGroup value={value}>
                    {options.map((option) => (
                        <Menu.RadioItem
                            key={option.value}
                            value={option.value}
                            asChild
                        >
                            <LinkComponent
                                href={option.href}
                                className={cn(
                                    'relative flex cursor-pointer items-center gap-3 rounded-sm py-2 pr-3 pl-8 outline-hidden select-none',
                                    'focus:bg-accent focus:text-accent-foreground data-[state=checked]:font-semibold',
                                    site ? 'min-h-11 text-small' : 'text-sm',
                                )}
                            >
                                <span className="pointer-events-none absolute left-2 flex size-4 items-center justify-center">
                                    <Menu.ItemIndicator>
                                        <CheckIcon
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                    </Menu.ItemIndicator>
                                </span>
                                <span className="grow">{option.label}</span>
                                {option.count !== undefined && (
                                    <span className="text-muted-foreground tabular-nums">
                                        {option.count}
                                    </span>
                                )}
                            </LinkComponent>
                        </Menu.RadioItem>
                    ))}
                </Menu.RadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
