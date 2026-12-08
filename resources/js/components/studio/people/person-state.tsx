import type { LucideIcon } from 'lucide-react';
import { CircleCheck, CircleSlash, Clock, MailWarning } from 'lucide-react';
import { cn } from '@/lib/utils';

export type PersonState = 'active' | 'invited' | 'expired' | 'disabled';

const states: Record<PersonState, { label: string; icon: LucideIcon }> = {
    active: { label: 'Active', icon: CircleCheck },
    invited: { label: 'Invited, not yet joined', icon: Clock },
    expired: { label: 'Invitation expired', icon: MailWarning },
    disabled: { label: 'Turned off', icon: CircleSlash },
};

/**
 * Where a person stands, in words with an icon; never colour alone.
 */
export function PersonStateLabel({ state }: { state: PersonState }) {
    const { label, icon: Icon } = states[state];

    return (
        <span
            data-slot="person-state"
            data-state={state}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 text-sm font-medium whitespace-nowrap',
                state === 'active' &&
                    'border-primary bg-primary text-primary-foreground',
                (state === 'invited' || state === 'expired') &&
                    'border-border bg-muted text-foreground',
                state === 'disabled' &&
                    'border-input bg-background text-muted-foreground',
            )}
        >
            <Icon aria-hidden="true" className="size-4" />
            {label}
        </span>
    );
}
