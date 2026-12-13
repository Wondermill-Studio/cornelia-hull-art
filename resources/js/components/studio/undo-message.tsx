import { Undo2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { aDialogIsOpen, afterDialogs } from '@/lib/after-dialogs';
import { cn } from '@/lib/utils';

/** How long an undo message stays, unless she is pointing at it or in it. */
export const UNDO_MESSAGE_DURATION = 15_000;

export type UndoMessageProps = {
    /** What just happened, in the past tense: "The piece was moved to the trash." */
    message: string;
    onUndo: () => void;
    undoLabel?: string;
    /** Shows a Close button. */
    onClose?: () => void;
    className?: string;
};

/**
 * A message saying what just happened, with an Undo button. Shown on its own
 * by showUndoMessage(); rendered directly only on the reference page.
 */
export function UndoMessage({
    message,
    onUndo,
    undoLabel = 'Undo',
    onClose,
    className,
}: UndoMessageProps) {
    return (
        <div
            data-slot="undo-message"
            className={cn(
                // The sentence has the whole width; the buttons sit under
                // it. Side by side, the sentence was left a column a few
                // words wide and the message stood seven lines tall.
                'grid w-full gap-3 rounded-lg border border-border bg-popover p-4 text-base text-popover-foreground shadow-lg',
                className,
            )}
        >
            <p className="min-w-0">{message}</p>
            <div className="flex items-center gap-3">
                <Button type="button" variant="outline" onClick={onUndo}>
                    <Undo2 aria-hidden="true" />
                    {undoLabel}
                </Button>
                {onClose && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="ml-auto"
                        onClick={onClose}
                        aria-label="Close this message"
                    >
                        <X aria-hidden="true" />
                    </Button>
                )}
            </div>
        </div>
    );
}

type TimedUndoMessageProps = UndoMessageProps & {
    duration: number;
    onExpire: () => void;
};

/**
 * UndoMessage with its own clock: it waits while the pointer is over it or
 * the keyboard focus is inside it, and starts again when both have left.
 */
function TimedUndoMessage({
    duration,
    onExpire,
    ...props
}: TimedUndoMessageProps) {
    const [hovered, setHovered] = useState(false);
    const [focused, setFocused] = useState(false);
    const remaining = useRef(duration);
    const paused = hovered || focused;

    useEffect(() => {
        if (paused) {
            return;
        }

        const startedAt = Date.now();
        const timer = window.setTimeout(onExpire, remaining.current);

        return () => {
            window.clearTimeout(timer);
            remaining.current = Math.max(
                0,
                remaining.current - (Date.now() - startedAt),
            );
        };
    }, [paused, onExpire]);

    return (
        <div
            data-paused={paused || undefined}
            onMouseEnter={() => setHovered(true)}
            onMouseLeave={() => setHovered(false)}
            onFocus={() => setFocused(true)}
            onBlur={(event) => {
                if (!event.currentTarget.contains(event.relatedTarget)) {
                    setFocused(false);
                }
            }}
            className="w-(--width)"
        >
            <UndoMessage {...props} />
        </div>
    );
}

export type ShowUndoMessageOptions = {
    message: string;
    onUndo: () => void;
    undoLabel?: string;
    /** At least 10 seconds; 15 by default. */
    duration?: number;
};

/**
 * Shows an undo message after a forgiving action, e.g. moving a piece to the
 * trash. It stays for 15 seconds (never less than 10), waits while she points
 * at it or tabs into it, and is announced politely. Alt+T also moves the
 * keyboard focus to it. Returns its id, for toast.dismiss().
 *
 *     showUndoMessage({ message: 'The piece was moved to the trash.', onUndo: restore });
 */
let undoMessages = 0;

export function showUndoMessage({
    message,
    onUndo,
    undoLabel,
    duration = UNDO_MESSAGE_DURATION,
}: ShowUndoMessageOptions): string | number {
    undoMessages += 1;
    const id = `undo-message-${undoMessages}`;

    const show = () =>
        toast.custom(
            (shown) => (
                <TimedUndoMessage
                    message={message}
                    undoLabel={undoLabel}
                    duration={Math.max(duration, 10_000)}
                    onExpire={() => toast.dismiss(shown)}
                    onUndo={() => {
                        toast.dismiss(shown);
                        onUndo();
                    }}
                    onClose={() => toast.dismiss(shown)}
                />
            ),
            // The message keeps its own time (above), so Sonner's clock is off.
            { id, duration: Infinity },
        );

    // Asked for while a dialog is open (the confirmation of the action it
    // undoes, still closing): shown once the dialog has gone, so that it
    // is not put in the page the dialog hides, and its time starts then.
    if (aDialogIsOpen()) {
        afterDialogs(() => true, show);
    } else {
        show();
    }

    return id;
}
