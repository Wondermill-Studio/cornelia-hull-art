import * as PopoverPrimitive from '@radix-ui/react-popover';
import { X } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { KeyboardEvent, MouseEvent, ReactNode } from 'react';
import { InfoMark } from '@/components/exhibition/info-mark';
import { focusRing } from '@/components/site/site-link';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { useIsLeavingPage } from '@/motion';

type TilePlacardProps = {
    title: string;
    /** The short line the tile has beside its title. */
    detail?: ReactNode;
    /** The tile's other notes, as it shows them under its title. */
    children?: ReactNode;
};

/**
 * The words of a tile that stands without them: an "i" over the corner of
 * its picture and, on pressing it, a small card with what the tile would
 * have said, like the one beside a piece on a gallery wall.
 *
 * It sits beside the tile's link and outside the frame that photographs
 * are dragged across, so a press on it is neither. While the card is open
 * a clear sheet lies over the page: the press that puts the card away does
 * only that, and cannot follow the link or start a drag underneath; a
 * press on another tile's "i" goes straight to that one. The page still
 * scrolls, and the card goes with its tile.
 *
 * Escape closes it and gives the focus back, and so does Tab past the end
 * of it, so a keyboard goes on from the tile it was at.
 */
export function TilePlacard({ title, detail, children }: TilePlacardProps) {
    const [open, setOpen] = useState(false);
    const [tip, setTip] = useState(false);
    const button = useRef<HTMLButtonElement>(null);
    const content = useRef<HTMLDivElement>(null);
    const titleId = useId();
    // A page on its way out (Back, with the card open) takes it along.
    const leaving = useIsLeavingPage();
    const shown = open && !leaving;

    const onSheetClick = (event: MouseEvent) => {
        const other = document
            .elementsFromPoint(event.clientX, event.clientY)
            .map((element) => element.closest<HTMLElement>('[data-tile-info]'))
            .find(Boolean);

        setOpen(false);

        if (other && other !== button.current) {
            other.click();
        }
    };

    const onKeyDown = (event: KeyboardEvent) => {
        // The card is at the end of the document; Tab must not go on there.
        if (
            event.key === 'Tab' &&
            (event.shiftKey || event.target !== content.current)
        ) {
            event.preventDefault();
            setOpen(false);
        }
    };

    return (
        <PopoverPrimitive.Root open={shown} onOpenChange={setOpen}>
            <TooltipProvider delayDuration={300}>
                <Tooltip open={tip && !shown} onOpenChange={setTip}>
                    <TooltipTrigger asChild>
                        <PopoverPrimitive.Trigger asChild>
                            <button
                                ref={button}
                                type="button"
                                aria-label={`About ${title}`}
                                aria-describedby={undefined}
                                data-tile-info=""
                                className="photo-info"
                            >
                                <span className="photo-info__disc">
                                    <InfoMark bare className="size-4" />
                                </span>
                            </button>
                        </PopoverPrimitive.Trigger>
                    </TooltipTrigger>
                    <TooltipContent>{title}</TooltipContent>
                </Tooltip>
            </TooltipProvider>
            <PopoverPrimitive.Portal>
                <div className="contents">
                    {shown && (
                        <div
                            aria-hidden="true"
                            data-placard-sheet=""
                            className="fixed inset-0 z-40"
                            onClick={onSheetClick}
                        />
                    )}
                    <PopoverPrimitive.Content
                        ref={content}
                        aria-labelledby={titleId}
                        data-test="tile-placard"
                        side="bottom"
                        align="end"
                        sideOffset={2}
                        collisionPadding={12}
                        hideWhenDetached
                        // The sheet answers a press outside, on its click.
                        onPointerDownOutside={(event) => event.preventDefault()}
                        // To the card itself, not to its "Close".
                        onOpenAutoFocus={(event) => {
                            event.preventDefault();
                            content.current?.focus({ preventScroll: true });
                        }}
                        onCloseAutoFocus={(event) => {
                            event.preventDefault();

                            const at = document.activeElement;

                            // Not from another card that has opened since.
                            if (
                                at === null ||
                                at === document.body ||
                                content.current?.contains(at)
                            ) {
                                button.current?.focus({ preventScroll: true });
                                // The title was just read: no tooltip for
                                // the focus coming back.
                                setTip(false);
                            }
                        }}
                        onKeyDown={onKeyDown}
                        className={cn(
                            'z-50 w-max max-w-[min(20rem,calc(100vw-1.5rem))] min-w-44 overflow-y-auto rounded-sm border border-border bg-popover p-1.5 font-body text-popover-foreground shadow-lg outline-none',
                            'max-h-(--radix-popover-content-available-height) data-[state=closed]:pointer-events-none',
                            'ease-standard animation-duration-fast data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0',
                        )}
                    >
                        <div className="flex flex-col gap-1.5 border border-border px-4 py-3.5">
                            <p
                                id={titleId}
                                className="font-heading text-h4 text-balance"
                            >
                                {title}
                            </p>
                            {detail && (
                                <p className="text-small text-muted-foreground">
                                    {detail}
                                </p>
                            )}
                            {children}
                        </div>
                        <PopoverPrimitive.Close
                            className={cn(
                                'sr-only top-2 right-2 place-items-center rounded-full bg-popover focus-visible:not-sr-only focus-visible:absolute focus-visible:grid focus-visible:size-8',
                                focusRing,
                                'outline-offset-0',
                            )}
                        >
                            <X aria-hidden="true" className="size-4" />
                            <span className="sr-only">Close</span>
                        </PopoverPrimitive.Close>
                    </PopoverPrimitive.Content>
                </div>
            </PopoverPrimitive.Portal>
        </PopoverPrimitive.Root>
    );
}
