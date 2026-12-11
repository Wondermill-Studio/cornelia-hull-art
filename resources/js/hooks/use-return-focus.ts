import { useCallback, useRef } from 'react';

const TABBABLE =
    'a[href], button:not(:disabled), input:not(:disabled):not([type="hidden"]), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])';

/** A part of the page worth returning to when the opener itself has gone. */
const REGION = '[data-slot="item-list-row"], section, form, main';

function usable(element: Element | null): element is HTMLElement {
    return (
        element instanceof HTMLElement &&
        element.isConnected &&
        element !== document.body &&
        !element.matches(':disabled, [aria-hidden="true"] *')
    );
}

/**
 * What opened a dialog: the control that had the focus, or, when that was
 * an entry of a menu (which closes, and is gone, as the dialog opens), the
 * button that opened the menu.
 */
function openerOf(active: Element | null): HTMLElement | null {
    if (!(active instanceof HTMLElement) || active === document.body) {
        return null;
    }

    const menu = active.closest('[role="menu"]');
    const labelledBy = menu?.getAttribute('aria-labelledby');

    if (labelledBy) {
        return document.getElementById(labelledBy) ?? active;
    }

    return active;
}

/**
 * Gives the keyboard focus back when a dialog closes (WCAG 2.2, 2.4.3).
 *
 * Radix returns focus to a dialog's own trigger. A dialog opened by state
 * has no trigger, so on closing the focus fell to the page's body and the
 * next Tab began again at "Skip to main content", far above her place.
 *
 * This remembers what had the focus as the dialog opened and, when the
 * dialog has closed and nothing else has taken the focus, gives it back:
 * to that control; if it has gone or is switched off, to the first control
 * of the nearest part of the page that is still there. A screen that moves
 * the focus itself afterwards (an action's answer,
 * hooks/use-action-answer.ts) still has the last word.
 *
 *     const focus = useReturnFocus();
 *     <DialogPrimitive.Content
 *         onOpenAutoFocus={(event) => { focus.remember(); … }}
 *         onCloseAutoFocus={focus.giveBack}
 *     />
 */
export function useReturnFocus() {
    const opener = useRef<HTMLElement | null>(null);
    const around = useRef<HTMLElement[]>([]);

    /** Call from `onOpenAutoFocus`, before the dialog takes the focus. */
    const remember = useCallback(() => {
        const element = openerOf(document.activeElement);
        opener.current = element;
        around.current = [];

        for (
            let parent = element?.parentElement ?? null;
            parent !== null;
            parent = parent.parentElement
        ) {
            if (parent.matches(REGION)) {
                around.current.push(parent);
            }
        }
    }, []);

    /** Pass as `onCloseAutoFocus`. */
    const giveBack = useCallback(() => {
        const remembered = opener.current;
        const regions = around.current;
        opener.current = null;
        around.current = [];

        // After Radix has had its turn (it focuses the dialog's trigger,
        // when there is one), and before anything a screen schedules.
        queueMicrotask(() => {
            const active = document.activeElement;

            if (active !== null && active !== document.body) {
                return;
            }

            if (usable(remembered)) {
                remembered.focus({ preventScroll: true });

                return;
            }

            for (const region of regions) {
                if (!region.isConnected) {
                    continue;
                }

                const first = Array.from(
                    region.querySelectorAll<HTMLElement>(TABBABLE),
                ).find(usable);

                if (first) {
                    first.focus({ preventScroll: true });

                    return;
                }
            }
        });
    }, []);

    return { remember, giveBack };
}
