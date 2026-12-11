import { newSaveId } from '@/lib/saving/transport';

/**
 * A positive answer for an Inertia form that must not be wrong about
 * success (App\Http\Middleware\ConfirmSubmissions).
 *
 * Inertia calls onSuccess whenever the page it lands on carries no errors.
 * A refused form's errors travel there in the server session, and if they
 * do not arrive, the refusal looks exactly like a success. So:
 *
 *     const sent = submission();
 *     router.put(url, data, {
 *         headers: sent.headers,
 *         onSuccess: () => {
 *             if (!sent.confirmed()) {
 *                 // Keep what she typed; say it may not have been saved.
 *                 return;
 *             }
 *             // Only now: "Saved", clear the form, replace values.
 *         },
 *     });
 */
export type Submission = {
    headers: Record<string, string>;
    /** Whether the server said it carried out this very request. */
    confirmed: () => boolean;
};

export const SUBMISSION_HEADER = 'X-Submission';

const COOKIE = 'submission';

/** What she is told when a form's answer did not confirm it. */
export const NOT_CONFIRMED =
    'That may not have been saved, so what you typed is still here. Please try again.';

/** The same, for an action with nothing typed: a button that does a thing. */
export const ACTION_NOT_CONFIRMED =
    'The studio could not confirm that was done. Look at the list, and try again if it has not changed.';

export function submission(): Submission {
    const id = newSaveId();

    return {
        headers: { [SUBMISSION_HEADER]: id },
        confirmed: () =>
            document.cookie
                .split('; ')
                .some((part) => part === `${COOKIE}=${id}`),
    };
}
