import { CircleAlert } from 'lucide-react';
import type { ReactElement, ReactNode } from 'react';
import { cloneElement, useId } from 'react';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

type ControlProps = {
    id?: string;
    className?: string;
    'aria-describedby'?: string;
    'aria-invalid'?: boolean | 'true' | 'false';
    'aria-required'?: boolean | 'true' | 'false';
};

export type FieldProps = {
    /** What the field is, in her words. */
    label: ReactNode;
    /** A short line of help under the label. */
    hint?: ReactNode;
    /**
     * Something small of the field's own beside its label, at the right:
     * a tick that says how the field is used. It has its own label; it is
     * not the field's control.
     */
    aside?: ReactNode;
    /** What went wrong, in plain words. Shown above the control, announced with it. */
    error?: string;
    /** Adds "(required)" to the label and tells assistive technology. */
    required?: boolean;
    /** Adds "(optional)" to the label. Mark whichever kind is rarer on a form. */
    optional?: boolean;
    /** The control's id; otherwise its own id, otherwise a generated one. */
    id?: string;
    className?: string;
    /** Exactly one control: Input, textarea, Select trigger, PasswordInput… */
    children: ReactElement<ControlProps>;
};

/**
 * One labelled form field: label, optional hint, error message and the
 * control, with `id`, `aria-describedby`, `aria-invalid` and `aria-required`
 * wired onto the control for you.
 *
 *     <Field label="Title" hint="As it should appear on the site." error={errors.title} required>
 *         <Input name="title" defaultValue={piece.title} />
 *     </Field>
 */
export function Field({
    label,
    hint,
    aside,
    error,
    required = false,
    optional = false,
    id,
    className,
    children,
}: FieldProps) {
    const generated = useId();
    const controlId = id ?? children.props.id ?? `field${generated}`;
    const hintId = hint ? `${controlId}-hint` : undefined;
    const errorId = error ? `${controlId}-error` : undefined;
    const describedBy =
        [errorId, hintId, children.props['aria-describedby']]
            .filter(Boolean)
            .join(' ') || undefined;

    return (
        <div
            data-slot="studio-field"
            data-invalid={error ? true : undefined}
            className={cn(
                'grid gap-2',
                error && 'border-l-4 border-destructive pl-4',
                className,
            )}
        >
            <div
                data-slot="studio-field-heading"
                className={cn(
                    aside &&
                        'flex flex-wrap items-center justify-between gap-x-6 gap-y-1',
                )}
            >
                <Label
                    htmlFor={controlId}
                    className="text-base leading-snug font-semibold"
                >
                    <span>
                        {label}
                        {required && (
                            <span className="font-normal text-muted-foreground">
                                {' '}
                                (required)
                            </span>
                        )}
                        {optional && !required && (
                            <span className="font-normal text-muted-foreground">
                                {' '}
                                (optional)
                            </span>
                        )}
                    </span>
                </Label>
                {aside}
            </div>

            {hint && (
                <p id={hintId} className="text-base text-muted-foreground">
                    {hint}
                </p>
            )}

            {error && (
                <p
                    id={errorId}
                    className="flex items-start gap-2 text-base font-medium text-destructive-foreground"
                >
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{error}</span>
                </p>
            )}

            {cloneElement(children, {
                id: controlId,
                // What she types reads at the studio's base size, not the
                // smaller size the shared input uses on wide screens.
                className: cn('md:text-base', children.props.className),
                'aria-describedby': describedBy,
                'aria-invalid': error ? true : children.props['aria-invalid'],
                'aria-required': required
                    ? true
                    : children.props['aria-required'],
            })}
        </div>
    );
}
