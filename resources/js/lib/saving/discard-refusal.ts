import type { ActionResult } from './save-queue';

/**
 * Discard changes did not work: her changes are still in the editor. Why,
 * in her words, for a piece or a page.
 */
export function discardRefusal(result: ActionResult, noun: string): string {
    const why =
        result.ok || result.reason === 'failed' || result.reason === 'invalid'
            ? ''
            : result.reason === 'offline'
              ? ': the studio could not be reached'
              : result.reason === 'signed-out'
                ? ': you were signed out'
                : result.reason === 'conflict'
                  ? `: this ${noun} was changed somewhere else`
                  : '';

    return `Your changes were not discarded${why}. They are still here, as you left them. Try again in a moment.`;
}
