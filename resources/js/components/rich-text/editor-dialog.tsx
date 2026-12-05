import type { Editor } from '@tiptap/react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

/**
 * The shared frame of the link and picture dialogs: a form with a title, a
 * description, the fields and Cancel / submit buttons. When it closes, focus
 * goes back to the writing area rather than the toolbar button.
 *
 * Put the form's fields in a component that is mounted only while the dialog
 * is open, so they start fresh every time.
 */
export function EditorDialog({
    editor,
    open,
    onOpenChange,
    children,
}: {
    editor: Editor;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    children: ReactNode;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    editor.commands.focus();
                }}
            >
                {children}
            </DialogContent>
        </Dialog>
    );
}

export function EditorDialogForm({
    title,
    description,
    submitLabel,
    busy = false,
    extraAction,
    onSubmit,
    onCancel,
    children,
}: {
    title: string;
    description: string;
    /** Text of the submit button; pass a spinner and text while busy. */
    submitLabel: ReactNode;
    busy?: boolean;
    /** An optional button on the left of the footer, such as "Remove link". */
    extraAction?: ReactNode;
    onSubmit: () => void;
    onCancel: () => void;
    children: ReactNode;
}) {
    function submit(event: FormEvent<HTMLFormElement>) {
        // The dialog is portalled, but React events still bubble to a form
        // that contains the editor. Do not submit that one.
        event.preventDefault();
        event.stopPropagation();
        onSubmit();
    }

    return (
        <form onSubmit={submit} className="grid gap-4" noValidate>
            <DialogHeader>
                <DialogTitle>{title}</DialogTitle>
                <DialogDescription>{description}</DialogDescription>
            </DialogHeader>

            {children}

            <DialogFooter className="gap-2 sm:justify-between">
                {extraAction ?? <span />}
                <div className="flex flex-col-reverse gap-2 sm:flex-row">
                    <Button
                        type="button"
                        variant="ghost"
                        size="lg"
                        className="h-11"
                        onClick={onCancel}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        size="lg"
                        className="h-11"
                        disabled={busy}
                    >
                        {submitLabel}
                    </Button>
                </div>
            </DialogFooter>
        </form>
    );
}

/** A labelled input with its error message, wired up for screen readers. */
export function DialogTextField({
    id,
    label,
    error,
    className,
    ...props
}: {
    id: string;
    label: string;
    error: string | null;
} & Omit<ComponentProps<typeof Input>, 'id' | 'aria-invalid'>) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id} className="text-base">
                {label}
            </Label>
            <Input
                id={id}
                className={cn('h-11 text-base', className)}
                aria-invalid={error !== null}
                aria-describedby={error ? `${id}-error` : undefined}
                autoComplete="off"
                {...props}
            />
            {error && (
                <p
                    id={`${id}-error`}
                    role="alert"
                    className="text-sm text-destructive-foreground"
                >
                    {error}
                </p>
            )}
        </div>
    );
}

export function DialogCheckbox({
    id,
    label,
    checked,
    disabled,
    onCheckedChange,
}: {
    id: string;
    label: string;
    checked: boolean;
    disabled?: boolean;
    onCheckedChange: (checked: boolean) => void;
}) {
    return (
        <div className="flex items-center gap-3">
            <Checkbox
                id={id}
                className="size-6"
                checked={checked}
                disabled={disabled}
                onCheckedChange={(value) => onCheckedChange(value === true)}
            />
            <Label htmlFor={id} className="text-base">
                {label}
            </Label>
        </div>
    );
}

/** Moves focus to the first field that failed validation. */
export function focusFirst(ids: (string | false)[]): void {
    const id = ids.find((value): value is string => value !== false);

    if (id) {
        document.getElementById(id)?.focus();
    }
}
