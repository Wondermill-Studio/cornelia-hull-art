import { useEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';

/**
 * Whether an element has come within `margin` of the screen, and stays so
 * once it has. For private pictures the studio serves through PHP: each is
 * a request and a database connection, and the host allows only about 20
 * new connections a second (docs/plans/database-connections.md). The
 * browser's own `loading="lazy"` counts anything within about 1,250 px of a
 * desktop screen as near, so a list of 30 still asked for 28 at once.
 *
 * False on the server and on the first render, so that server rendering
 * and the page in the browser agree.
 */
export function useNearViewport<T extends Element>(
    margin = '200px',
): [RefObject<T | null>, boolean] {
    const ref = useRef<T>(null);
    const [near, setNear] = useState(false);

    useEffect(() => {
        const element = ref.current;

        if (near || element === null) {
            return;
        }

        if (typeof IntersectionObserver === 'undefined') {
            setNear(true);

            return;
        }

        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    setNear(true);
                    observer.disconnect();
                }
            },
            { rootMargin: `${margin} 0px` },
        );

        observer.observe(element);

        return () => observer.disconnect();
    }, [margin, near]);

    return [ref, near];
}
