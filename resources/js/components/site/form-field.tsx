import type { ReactNode } from 'react';
import { Label } from '@/components/ui/label';

/**
 * One field of a public form (Contact, a request, a commission): its
 * label, an optional hint, the server's message when it was refused, and
 * the control, which is told the ids of the words that describe it.
 */
export function FormField({
    id,
    label,
    hint,
    error,
    children,
}: {
    id: string;
    label: string;
    hint?: string;
    error?: string;
    /** The control, given the ids of the words that describe it. */
    children: (describedBy: string | undefined) => ReactNode;
}) {
    const hintId = hint ? `${id}-hint` : undefined;
    const errorId = error ? `${id}-error` : undefined;

    return (
        <div className="grid gap-2">
            <Label
                htmlFor={id}
                className="text-body leading-snug font-semibold"
            >
                {label}
            </Label>
            {hint && (
                <p id={hintId} className="text-small text-muted-foreground">
                    {hint}
                </p>
            )}
            {error && (
                <p
                    id={errorId}
                    className="text-body font-semibold text-destructive-foreground"
                >
                    {error}
                </p>
            )}
            {children([errorId, hintId].filter(Boolean).join(' ') || undefined)}
        </div>
    );
}
