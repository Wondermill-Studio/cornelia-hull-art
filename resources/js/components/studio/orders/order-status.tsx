import type { LucideIcon } from 'lucide-react';
import {
    Ban,
    CircleAlert,
    CircleCheck,
    CircleSlash,
    Hourglass,
    Package,
    Undo2,
} from 'lucide-react';
import { cn } from '@/lib/utils';
import type { OrderStatusView } from '@/types';

const ICONS: Record<OrderStatusView['key'], LucideIcon> = {
    attention: CircleAlert,
    to_send: Package,
    to_refund: Undo2,
    waiting: Hourglass,
    sent: CircleCheck,
    partly_refunded: Undo2,
    refunded: Undo2,
    cancelled: Ban,
    not_completed: CircleSlash,
};

/** The statuses that ask her to do something: filled, like a waiting message. */
const TO_DO: OrderStatusView['key'][] = ['attention', 'to_send', 'to_refund'];

/**
 * An order's one plain status, in words with an icon. Never colour alone:
 * the statuses differ in words and icon, and those that need doing are
 * filled.
 */
export function OrderStatusLabel({ status }: { status: OrderStatusView }) {
    const Icon = ICONS[status.key];
    const toDo = TO_DO.includes(status.key);

    return (
        <span
            data-slot="order-status"
            data-state={status.key}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 text-sm font-medium whitespace-nowrap',
                toDo
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-input bg-background text-muted-foreground',
            )}
        >
            <Icon aria-hidden="true" className="size-4" />
            {status.label}
        </span>
    );
}
