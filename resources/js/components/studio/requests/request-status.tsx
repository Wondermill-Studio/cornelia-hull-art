import type { LucideIcon } from 'lucide-react';
import {
    Ban,
    CircleCheck,
    CircleSlash,
    Hourglass,
    Inbox,
    PencilLine,
    TimerOff,
    Undo2,
} from 'lucide-react';
import { cn } from '@/lib/utils';
import type { RequestStatusView } from '@/types';

const ICONS: Record<RequestStatusView['key'], LucideIcon> = {
    new: Inbox,
    draft: PencilLine,
    being_withdrawn: Undo2,
    ran_out: TimerOff,
    withdrawn: Undo2,
    quoted: Hourglass,
    paid: CircleCheck,
    declined: Ban,
    closed: CircleSlash,
};

/**
 * A request's one plain status, in words with an icon. Never colour
 * alone: the statuses differ in words and icon, and those that wait for
 * her are filled, like an order that needs doing.
 */
export function RequestStatusLabel({ status }: { status: RequestStatusView }) {
    const Icon = ICONS[status.key];

    return (
        <span
            data-slot="request-status"
            data-state={status.key}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 text-sm font-medium whitespace-nowrap',
                status.toDo
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-input bg-background text-muted-foreground',
            )}
        >
            <Icon aria-hidden="true" className="size-4" />
            {status.label}
        </span>
    );
}
