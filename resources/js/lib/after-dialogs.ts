/**
 * Whether a dialog is on the page, closing ones included. While one is, a
 * modal dialog hides the rest of the page from assistive technology
 * (`aria-hidden` on everything outside it) and covers it: a notice put
 * there is neither seen nor read out.
 */
export function aDialogIsOpen(): boolean {
    return (
        typeof document !== 'undefined' &&
        document.querySelector('[role="alertdialog"], [role="dialog"]') !== null
    );
}

/**
 * Runs `then` once `ready()` holds and no dialog is left on the page.
 *
 * A confirmation that is still closing holds the keyboard focus until it
 * has gone, and then gives it back to the button that opened it, a moment
 * after it leaves the page. Whatever is focused before that loses the
 * focus again; so the focus is moved only afterwards, and stays where it
 * was put. A notice shown only then is in the page she can reach and is
 * read out as it arrives.
 *
 * Gives up after about two seconds of frames, so a dialog that stays (one
 * she is working in) never holds a notice back for long. Returns the undo.
 */
export function afterDialogs(ready: () => boolean, then: () => void) {
    let frame = 0;
    let timer = 0;
    let waited = 0;

    const look = () => {
        if (waited++ < 120 && (!ready() || aDialogIsOpen())) {
            frame = requestAnimationFrame(look);

            return;
        }

        timer = window.setTimeout(then, 0);
    };

    look();

    return () => {
        cancelAnimationFrame(frame);
        window.clearTimeout(timer);
    };
}
