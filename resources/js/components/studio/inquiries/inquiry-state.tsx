import { CircleCheck, MailQuestion } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * Whether a visitor's message still waits for an answer, in words with an
 * icon. Never colour alone: the two differ in words, icon and fill.
 */
export function InquiryStateLabel({ handled }: { handled: boolean }) {
    const Icon = handled ? CircleCheck : MailQuestion;

    return (
        <span
            data-slot="inquiry-state"
            data-state={handled ? 'answered' : 'waiting'}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 text-sm font-medium whitespace-nowrap',
                handled
                    ? 'border-input bg-background text-muted-foreground'
                    : 'border-primary bg-primary text-primary-foreground',
            )}
        >
            <Icon aria-hidden="true" className="size-4" />
            {handled ? 'Answered' : 'Waiting for an answer'}
        </span>
    );
}
