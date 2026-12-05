import { useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { cn } from '@/lib/utils';

export type FilterOption = {
    value: string;
    label: string;
    /** Shown after the label: "Stones · 106". */
    count?: number;
    /** Give every option an href to render the pills as links. */
    href?: string;
};

type FilterPillsProps = {
    options: FilterOption[];
    /** The selected option (controlled). */
    value?: string;
    /** The option selected at first (uncontrolled). Defaults to the first. */
    defaultValue?: string;
    onValueChange?: (value: string) => void;
    /** Accessible name of the group, e.g. "Filter by category". */
    label: string;
    className?: string;
};

const pill = cn(
    'inline-flex min-h-11 items-center gap-1.5 rounded-full px-4.5 py-2.5 text-small font-semibold whitespace-nowrap transition-colors motion-reduce:transition-none',
    focusRing,
);

const pillState = (selected: boolean) =>
    selected
        ? 'bg-primary text-primary-foreground'
        : 'bg-secondary text-secondary-foreground hover:underline underline-offset-4';

function PillText({ option }: { option: FilterOption }) {
    return (
        <>
            {option.label}
            {option.count !== undefined && (
                <span className="tabular-nums">· {option.count}</span>
            )}
        </>
    );
}

/**
 * A single choice from a row of pills, with optional counts.
 *
 * With an href on every option the pills are links (a navigation; the
 * current one is marked aria-current) and each choice loads its URL.
 * Otherwise they are a radio group: Tab reaches the selected pill, the
 * arrow keys, Home and End move the choice. Controlled with `value` and
 * `onValueChange`, or uncontrolled with `defaultValue`.
 */
export function FilterPills({
    options,
    value,
    defaultValue,
    onValueChange,
    label,
    className,
}: FilterPillsProps) {
    const [ownValue, setOwnValue] = useState(defaultValue ?? options[0]?.value);
    const pills = useRef<(HTMLButtonElement | null)[]>([]);
    const selected = value ?? ownValue;
    const list = cn('flex flex-wrap gap-2.5', className);

    if (options.length > 0 && options.every((option) => option.href)) {
        return (
            <nav aria-label={label}>
                <ul className={list}>
                    {options.map((option) => (
                        <li key={option.value}>
                            <SiteLink
                                href={option.href ?? ''}
                                aria-current={
                                    option.value === selected
                                        ? 'page'
                                        : undefined
                                }
                                className={cn(
                                    pill,
                                    pillState(option.value === selected),
                                )}
                            >
                                <PillText option={option} />
                            </SiteLink>
                        </li>
                    ))}
                </ul>
            </nav>
        );
    }

    const anySelected = options.some((option) => option.value === selected);

    const choose = (index: number) => {
        const next = options[index].value;

        setOwnValue(next);
        onValueChange?.(next);
        pills.current[index]?.focus();
    };

    const onKeyDown = (event: KeyboardEvent, index: number) => {
        const last = options.length - 1;
        const next = index === last ? 0 : index + 1;
        const previous = index === 0 ? last : index - 1;
        const targets: Record<string, number> = {
            ArrowRight: next,
            ArrowDown: next,
            ArrowLeft: previous,
            ArrowUp: previous,
            Home: 0,
            End: last,
        };
        const target = targets[event.key] as number | undefined;

        if (target !== undefined) {
            event.preventDefault();
            choose(target);
        }
    };

    return (
        <div role="radiogroup" aria-label={label} className={list}>
            {options.map((option, index) => {
                const checked = option.value === selected;

                return (
                    <button
                        key={option.value}
                        ref={(element) => {
                            pills.current[index] = element;
                        }}
                        type="button"
                        role="radio"
                        aria-checked={checked}
                        tabIndex={
                            checked || (!anySelected && index === 0) ? 0 : -1
                        }
                        onClick={() => choose(index)}
                        onKeyDown={(event) => onKeyDown(event, index)}
                        className={cn(
                            pill,
                            'cursor-pointer',
                            pillState(checked),
                        )}
                    >
                        <PillText option={option} />
                    </button>
                );
            })}
        </div>
    );
}
