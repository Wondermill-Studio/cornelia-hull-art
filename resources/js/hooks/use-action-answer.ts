import { useCallback, useEffect, useRef, useState } from 'react';

/** The place every screen has: under the page's title. */
export const ANSWER_AT_TOP = 'top';

const instantly = () =>
    typeof window !== 'undefined' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Clear of the phone header above and the window's edge below. */
const HEADROOM = 88;
const FOOTROOM = 16;

/**
 * Scrolls only when `element` is not wholly in view, and then only as far
 * as it takes: something already on her screen never moves.
 */
function bringIntoView(element: HTMLElement, block: ScrollLogicalPosition) {
    const box = element.getBoundingClientRect();

    if (box.top >= HEADROOM && box.bottom <= window.innerHeight - FOOTROOM) {
        return;
    }

    element.scrollIntoView({
        block,
        behavior: instantly() ? 'auto' : 'smooth',
    });
}

/**
 * Runs `then` once `ready()` holds and no dialog is left on the page.
 *
 * A confirmation that is still closing holds the keyboard focus until it
 * has gone, and then gives it back to the button that opened it, a moment
 * after it leaves the page. Whatever is focused before that loses the
 * focus again; so the focus is moved only afterwards, and stays where it
 * was put.
 *
 * The wait begins when the server has answered (`answered()` and
 * `refused()` are called then), so however long the server took is not
 * counted: a confirmation that stayed open for the answer has only to
 * leave. Gives up after about two seconds of frames. Returns the undo.
 */
function afterDialogs(ready: () => boolean, then: () => void) {
    let frame = 0;
    let timer = 0;
    let waited = 0;

    const look = () => {
        if (
            waited++ < 120 &&
            (!ready() ||
                document.querySelector('[role="alertdialog"], [role="dialog"]'))
        ) {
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

/**
 * The Studio's answer to an action is shown where she pressed, and seen.
 *
 * A long Studio page (an order, a request) answers every action in a
 * sentence. Shown in one fixed place, that sentence is off the screen for
 * most buttons. So each action names the places its answer may be shown,
 * nearest first; the answer is drawn at the first one the page still has
 * (the form she pressed in may be gone once the action is done), and under
 * the page's title when none is left.
 *
 *     const answers = useActionAnswer((place) => places.has(place));
 *     // when the server has answered:
 *     answers.answered(['send', 'parcels']);
 *     // when it refused a field:
 *     answers.refused();
 *     // where an answer may be drawn:
 *     {answers.place === 'send' && <div ref={answers.ref} tabIndex={-1}>…</div>}
 *
 * After `answered()` the answer takes the keyboard focus, so the next Tab
 * goes on from it, and is scrolled into view only if it is not already
 * there. After `refused()` the first field the server refused (inside
 * `root`) takes the focus instead; a refusal that belongs to no field is
 * brought into view. Both wait until a closing confirmation has gone and
 * given the focus back. Nothing moves under reduced motion except by a
 * jump.
 *
 * Give the answer's element `scroll-mt-24 scroll-mb-6` so it clears the
 * Studio's phone header.
 */
export function useActionAnswer(available: (place: string) => boolean) {
    const ref = useRef<HTMLDivElement>(null);
    const root = useRef<HTMLDivElement>(null);
    const [wanted, setWanted] = useState<string[]>([]);
    const [answeredTimes, setAnsweredTimes] = useState(0);
    const [refusedTimes, setRefusedTimes] = useState(0);

    useEffect(() => {
        if (answeredTimes === 0) {
            return;
        }

        return afterDialogs(
            () => ref.current !== null,
            () => {
                const answer = ref.current;

                if (answer === null) {
                    return;
                }

                answer.focus({ preventScroll: true });
                bringIntoView(answer, 'nearest');
            },
        );
    }, [answeredTimes]);

    useEffect(() => {
        if (refusedTimes === 0) {
            return;
        }

        // The same wait as for an answer: a field focused while the
        // confirmation is still closing loses the focus to the button
        // that opened it.
        return afterDialogs(
            () => true,
            () => {
                const first = root.current?.querySelector<HTMLElement>(
                    '[aria-invalid="true"], [role="alert"]',
                );

                if (!first) {
                    return;
                }

                if (first.matches('[aria-invalid="true"]')) {
                    first.focus({ preventScroll: true });
                }

                // The whole field, so its label and the refusal above it
                // show too.
                bringIntoView(
                    first.closest<HTMLElement>('[data-slot="studio-field"]') ??
                        first,
                    'center',
                );
            },
        );
    }, [refusedTimes]);

    const answered = useCallback((places: string[]) => {
        setWanted(places);
        setAnsweredTimes((times) => times + 1);
    }, []);

    const refused = useCallback(() => {
        setRefusedTimes((times) => times + 1);
    }, []);

    return {
        /** Goes on the answer's element, wherever it is drawn. */
        ref,
        /** Goes on the element that holds the page's forms. */
        root,
        /** Where the answer is drawn now. */
        place: wanted.find(available) ?? ANSWER_AT_TOP,
        answered,
        refused,
    };
}
