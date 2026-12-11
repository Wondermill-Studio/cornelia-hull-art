import { ExternalLink } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { TOUCH } from './photos-field';
import type { PieceOnSite } from './types';

type Props = {
    site: PieceOnSite | undefined;
    /** Changes she has made here that the site does not show yet. */
    unsaved: boolean;
    /** What is being viewed, for the note about unsaved changes. */
    noun?: 'piece' | 'page';
};

/**
 * "View on site": the piece's public page (or a page's own) in a new tab, so the editor, and
 * whatever is typed in it, stays as it is. It is a plain link to another
 * tab, so nothing here asks about unsaved changes.
 *
 * A piece visitors cannot see has no page to open and no preview: the
 * action is shown switched off, with the reason beside it.
 */
export function ViewOnSite({ site, unsaved, noun = 'piece' }: Props) {
    const noteId = useId();

    if (!site) {
        return null;
    }

    if (site.url === null) {
        return (
            <div
                data-slot="view-on-site"
                className="grid justify-items-end gap-1"
            >
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    className={cn(
                        TOUCH,
                        'cursor-not-allowed opacity-60 hover:bg-background hover:text-foreground',
                    )}
                    aria-disabled="true"
                    aria-describedby={noteId}
                    data-available="false"
                    onClick={(event) => event.preventDefault()}
                >
                    View on site
                    <ExternalLink aria-hidden="true" />
                </Button>
                <p id={noteId} className="text-base text-muted-foreground">
                    {site.reason}
                </p>
            </div>
        );
    }

    return (
        <div data-slot="view-on-site" className="grid justify-items-end gap-1">
            <Button asChild variant="outline" size="lg" className={TOUCH}>
                <a
                    href={site.url}
                    target="_blank"
                    rel="noopener"
                    data-available="true"
                    aria-describedby={unsaved ? noteId : undefined}
                >
                    View on site
                    <ExternalLink aria-hidden="true" />
                    <span className="sr-only">(opens in a new tab)</span>
                </a>
            </Button>
            {unsaved && (
                <p
                    id={noteId}
                    className="max-w-xs text-right text-base text-muted-foreground"
                >
                    The site shows the {noun} as it was last saved.
                </p>
            )}
        </div>
    );
}
