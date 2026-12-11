import { useEffect, useRef } from 'react';

/**
 * A refusal that listed things to put right is finished with when the last
 * of them has been put right: its headline must not stay on over an empty
 * list. `open` is how many things are still listed. A refusal that never
 * listed anything (the studio could not be reached, say) is left alone.
 *
 *     useClearWhenResolved(message, missing.length, () => setMessage(null));
 */
export function useClearWhenResolved(
    message: string | null,
    open: number,
    clear: () => void,
): void {
    const listed = useRef(false);

    useEffect(() => {
        if (message === null) {
            listed.current = false;
        } else if (open > 0) {
            listed.current = true;
        } else if (listed.current) {
            listed.current = false;
            clear();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [message, open]);
}
