import * as DialogPrimitive from '@radix-ui/react-dialog';
import type { ReactNode } from 'react';
import { useRef } from 'react';
import { Button } from '@/components/ui/button';
import {
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from '@/components/ui/dialog';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { cn } from '@/lib/utils';

export type DecisionChoice = {
    label: string;
    onChoose: () => void;
    /** "primary" for the choice we recommend, "destructive" for a real loss. */
    tone?: 'primary' | 'quiet' | 'destructive';
    /** Focused when the dialog opens: the choice we recommend. */
    recommended?: boolean;
};

export type DecisionDialogProps = {
    open: boolean;
    title: string;
    description?: ReactNode;
    /** Two or three choices, the recommended one last. */
    choices: DecisionChoice[];
    children?: ReactNode;
};

/**
 * A question that only she can answer, such as what to do about changes
 * made somewhere else. Unlike ConfirmDialog there is no "Cancel": Escape,
 * clicking outside and a close button would each have to mean one of the
 * choices, so none of them closes it. The recommended choice has the focus.
 *
 *     <DecisionDialog
 *         open={conflict}
 *         title="This page was changed somewhere else."
 *         choices={[
 *             { label: 'Keep my version', onChoose: keepMine },
 *             { label: 'Show me the latest', onChoose: showLatest, tone: 'primary', recommended: true },
 *         ]}
 *     />
 */
export function DecisionDialog({
    open,
    title,
    description,
    choices,
    children,
}: DecisionDialogProps) {
    const recommendedRef = useRef<HTMLButtonElement>(null);
    // Opened by state, so there is no trigger to give the focus back to:
    // it returns to whatever had it as the question appeared.
    const focus = useReturnFocus();

    return (
        <DialogPrimitive.Root open={open}>
            <DialogPortal>
                <DialogOverlay />
                <DialogPrimitive.Content
                    role="alertdialog"
                    data-slot="decision-dialog"
                    onEscapeKeyDown={(event) => event.preventDefault()}
                    onPointerDownOutside={(event) => event.preventDefault()}
                    onInteractOutside={(event) => event.preventDefault()}
                    onOpenAutoFocus={(event) => {
                        focus.remember();
                        event.preventDefault();
                        recommendedRef.current?.focus();
                    }}
                    onCloseAutoFocus={focus.giveBack}
                    className={cn(
                        'fixed top-[50%] left-[50%] z-50 grid w-full max-w-[calc(100%-2rem)] translate-x-[-50%] translate-y-[-50%] gap-6 rounded-lg border border-border bg-background p-6 shadow-lg sm:max-w-xl',
                    )}
                >
                    <DialogHeader className="gap-3 text-left">
                        <DialogTitle className="text-2xl leading-snug">
                            {title}
                        </DialogTitle>
                        {description ? (
                            <DialogDescription className="text-base text-muted-foreground">
                                {description}
                            </DialogDescription>
                        ) : (
                            <DialogDescription className="sr-only">
                                {choices
                                    .map((choice) => choice.label)
                                    .join(' or ')}
                            </DialogDescription>
                        )}
                    </DialogHeader>
                    {children}
                    <DialogFooter className="gap-3 [&_[data-slot=button]]:text-base">
                        {choices.map((choice) => (
                            <Button
                                key={choice.label}
                                ref={
                                    choice.recommended
                                        ? recommendedRef
                                        : undefined
                                }
                                type="button"
                                size="lg"
                                variant={
                                    choice.tone === 'primary'
                                        ? 'default'
                                        : choice.tone === 'destructive'
                                          ? 'destructive'
                                          : 'outline'
                                }
                                onClick={choice.onChoose}
                            >
                                {choice.label}
                            </Button>
                        ))}
                    </DialogFooter>
                </DialogPrimitive.Content>
            </DialogPortal>
        </DialogPrimitive.Root>
    );
}
