import type { LucideIcon } from 'lucide-react';
import {
    CircleAlert,
    CircleCheck,
    CircleDashed,
    LoaderCircle,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

/** The four states of saving (plan section 7, "Autosave and recovery"). */
export type SaveStatus = 'saved' | 'saving' | 'unsaved' | 'failed';

export const saveStatusLabels: Record<SaveStatus, string> = {
    saved: 'Saved',
    saving: 'Saving…',
    unsaved: 'Not saved yet',
    failed: 'Couldn’t save',
};

const icons: Record<SaveStatus, LucideIcon> = {
    saved: CircleCheck,
    saving: LoaderCircle,
    unsaved: CircleDashed,
    failed: CircleAlert,
};

/**
 * What goes between the state and its detail. A detail that is a sentence
 * of its own ("Check the highlighted field.") follows a full stop; one that
 * carries the state on ("at 3:42 pm") follows a space.
 */
function joiner(label: string, detail: string): string {
    const sentence = /^[A-Z“"]/.test(detail);

    return sentence && !/[.…!?]$/.test(label) ? '. ' : ' ';
}

export type SaveStateProps = {
    status: SaveStatus;
    /** A few more words after the state, e.g. "Trying again…" or "at 3:42 pm". */
    detail?: string;
    /**
     * Shows a "Try now" button when the state is "Couldn't save" or "Not
     * saved yet" (the connection-dropped case in the plan).
     */
    onRetry?: () => void;
    retryLabel?: string;
    className?: string;
};

/**
 * Whether her work is saved, in words and an icon, always in one place (put
 * it in the ActionBar). Changes are announced politely to screen readers.
 * Presentation only: the save queue (work package 5) supplies `status`.
 *
 *     <SaveState status={queue.status} onRetry={queue.retry} />
 */
export function SaveState({
    status,
    detail,
    onRetry,
    retryLabel = 'Try now',
    className,
}: SaveStateProps) {
    const Icon = icons[status];
    const canRetry =
        onRetry !== undefined && (status === 'failed' || status === 'unsaved');

    return (
        <div
            data-slot="save-state"
            data-status={status}
            className={cn(
                'flex flex-wrap items-center gap-x-4 gap-y-2',
                className,
            )}
        >
            {/* The live region stays mounted; only its words change. */}
            <p
                role="status"
                aria-live="polite"
                aria-atomic="true"
                className={cn(
                    'flex items-center gap-2 text-base font-medium',
                    status === 'saved' && 'text-muted-foreground',
                    status === 'failed' && 'text-destructive-foreground',
                )}
            >
                <Icon
                    aria-hidden="true"
                    className={cn(
                        'size-5 shrink-0',
                        status === 'saving' && 'motion-safe:animate-spin',
                    )}
                />
                <span>
                    {saveStatusLabels[status]}
                    {detail && (
                        <span className="font-normal">
                            {joiner(saveStatusLabels[status], detail)}
                            {detail}
                        </span>
                    )}
                </span>
            </p>

            {canRetry && (
                <Button type="button" variant="outline" onClick={onRetry}>
                    {retryLabel}
                </Button>
            )}
        </div>
    );
}
