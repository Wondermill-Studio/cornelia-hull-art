import type { ReactElement, ReactNode } from 'react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

export type ConfirmDialogProps = {
    /** A question in her words: "Move this piece to the trash?" */
    title: string;
    /** What will happen, and how to undo it. */
    description?: ReactNode;
    /** Says what the button does: "Move to trash", never just "OK". */
    confirmLabel: string;
    /** The safe choice, focused when the dialog opens. */
    cancelLabel?: string;
    onConfirm: () => void;
    /** "destructive" colours the confirm button; keep it for real losses. */
    tone?: 'default' | 'destructive';
    /** Disables both buttons while the action runs. */
    processing?: boolean;
    /** The button that opens the dialog. Leave out to control `open` yourself. */
    trigger?: ReactElement;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
};

/**
 * Asks before a consequential action. The safe choice has the focus, Escape
 * cancels, and the confirm button names the action. For forgiving actions,
 * follow it with an UndoMessage rather than a sterner warning.
 *
 *     <ConfirmDialog
 *         trigger={<Button variant="outline">Move to trash…</Button>}
 *         title="Move this piece to the trash?"
 *         description="It comes off the site. You can bring it back from Trash."
 *         confirmLabel="Move to trash"
 *         onConfirm={trash}
 *     />
 */
export function ConfirmDialog({
    title,
    description,
    confirmLabel,
    cancelLabel = 'Cancel',
    onConfirm,
    tone = 'default',
    processing = false,
    trigger,
    open: openProp,
    onOpenChange,
}: ConfirmDialogProps) {
    const [openState, setOpenState] = useState(false);
    const open = openProp ?? openState;
    const cancelRef = useRef<HTMLButtonElement>(null);

    const setOpen = (value: boolean) => {
        if (openProp === undefined) {
            setOpenState(value);
        }

        onOpenChange?.(value);
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            {trigger && <DialogTrigger asChild>{trigger}</DialogTrigger>}
            <DialogContent
                role="alertdialog"
                className="gap-6 sm:max-w-xl"
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    cancelRef.current?.focus();
                }}
            >
                <DialogHeader className="gap-3 pr-8 text-left">
                    <DialogTitle className="text-2xl leading-snug">
                        {title}
                    </DialogTitle>
                    {description ? (
                        <DialogDescription className="text-base text-muted-foreground">
                            {description}
                        </DialogDescription>
                    ) : (
                        <DialogDescription className="sr-only">
                            {confirmLabel}
                        </DialogDescription>
                    )}
                </DialogHeader>
                <DialogFooter className="gap-3 [&_[data-slot=button]]:text-base">
                    <Button
                        ref={cancelRef}
                        type="button"
                        variant="outline"
                        size="lg"
                        disabled={processing}
                        onClick={() => setOpen(false)}
                    >
                        {cancelLabel}
                    </Button>
                    <Button
                        type="button"
                        size="lg"
                        variant={
                            tone === 'destructive' ? 'destructive' : 'default'
                        }
                        disabled={processing}
                        onClick={() => {
                            onConfirm();

                            if (openProp === undefined) {
                                setOpen(false);
                            }
                        }}
                    >
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
