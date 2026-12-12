/**
 * The words for a studio address that is refused, missing or asked for
 * too often, shown in the studio's frame or the sign-in frame
 * (App\Http\ProblemPages; pages/studio/unavailable.tsx and
 * pages/auth/unavailable.tsx).
 */
export type UnavailableStatus = 403 | 404 | 429;

export type UnavailableWords = {
    title: string;
    detail: string;
    /** Whether asking again later can help. */
    passing: boolean;
};

export function unavailableWords(status: number): UnavailableWords {
    switch (status) {
        case 403:
            return {
                title: 'You can’t open this page',
                detail: 'It is not part of what your account can use. If you think it should be, ask the person who looks after the site.',
                passing: false,
            };
        case 429:
            return {
                title: 'Too many tries',
                detail: 'This was asked for too many times in a short while. Please wait a minute, then try again.',
                passing: true,
            };
        default:
            return {
                title: 'This page is not here',
                detail: 'The address may be mistyped, or what was here has been removed.',
                passing: false,
            };
    }
}
