import { Check, FlipHorizontal2, Trash2 } from 'lucide-react';
import { TOUCH } from '@/components/studio/photos/photo-parts';
import { showUndoMessage } from '@/components/studio/undo-message';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { PhotoFace, PhotoItem, Sides } from './types';
import type { ArtworkEditor } from './use-artwork-editor';

const NAMES: Record<PhotoFace, string> = { front: 'Front', reverse: 'Reverse' };

/** Which side this photo holds, if either. */
function sideOf(sides: Sides, id: number): PhotoFace | null {
    return sides.front === id
        ? 'front'
        : sides.reverse === id
          ? 'reverse'
          : null;
}

/**
 * Under one photograph, beside "Use as thumbnail": the piece's front and
 * reverse for the home page's "Turn it over" (D-297), chosen with one
 * button a photo.
 *
 * | Chosen so far | The photo that holds a side | Every other photo |
 * | ------------- | --------------------------- | ----------------- |
 * | Nothing       |                             | "Turn it over"    |
 * | The front     | "Front", pressed            | "Use as reverse"  |
 * | The reverse   | "Reverse", pressed          | "Use as front"    |
 * | Both          | each pressed                | no button         |
 *
 * What a press does is the editor's (useArtworkEditor, pressSide). The
 * pressed button is never taken away by its own press, so the focus
 * stays where she is.
 */
export function PhotoSideAction({
    item,
    index,
    editor,
}: {
    item: PhotoItem;
    index: number;
    editor: Pick<ArtworkEditor, 'sides' | 'pressSide'>;
}) {
    const { sides } = editor;
    const holds = sideOf(sides, item.id);
    const both = sides.front !== null && sides.reverse !== null;
    const none = sides.front === null && sides.reverse === null;

    if (holds === null && both) {
        return null;
    }

    const missing: PhotoFace = sides.front === null ? 'front' : 'reverse';
    const text =
        holds !== null
            ? NAMES[holds]
            : none
              ? 'Turn it over'
              : `Use as ${missing}`;

    return (
        <Button
            id={`photo-${item.id}-side`}
            type="button"
            variant="outline"
            data-slot="photo-side-action"
            data-side={holds ?? undefined}
            aria-pressed={holds !== null}
            aria-label={`${text}: photo ${index + 1}`}
            className={cn(
                TOUCH,
                holds !== null &&
                    'border-primary bg-accent text-accent-foreground',
            )}
            onClick={() => editor.pressSide(item.id)}
        >
            {holds !== null ? (
                <Check aria-hidden="true" />
            ) : (
                <FlipHorizontal2 aria-hidden="true" />
            )}
            {text}
        </Button>
    );
}

/** "photo 2", by where the photograph is in the list now. */
function photoName(photos: PhotoItem[], id: number | null): string | null {
    const at = id === null ? -1 : photos.findIndex((item) => item.id === id);

    return at < 0 ? null : `photo ${at + 1}`;
}

/**
 * After the photos and the thumbnail: what is chosen for "Turn it over",
 * in words, what is still to do, whether the home page chooses from the
 * piece (as last saved), and one button that clears both sides.
 *
 * A front and a reverse are kept only together. With one chosen and not
 * the other, this says so: nothing of it is saved until the second is.
 */
export function TurnItOverPanel({ editor }: { editor: ArtworkEditor }) {
    const { values, sides, onSite, record } = editor;
    const front = photoName(values.photos, sides.front);
    const reverse = photoName(values.photos, sides.reverse);
    const both = front !== null && reverse !== null;
    const one = !both && (front !== null || reverse !== null);
    const stored = record.values.photos;
    const storedFront =
        stored.find((item) => item.face === 'front')?.id ?? null;
    const storedReverse =
        stored.find((item) => item.face === 'reverse')?.id ?? null;
    const savedPair = storedFront !== null && storedReverse !== null;
    // What she sees here is what is saved: the same pair, or none.
    const saved = both
        ? sides.front === storedFront && sides.reverse === storedReverse
        : !savedPair;
    const state = record.turn_it_over;

    const clear = () => {
        const earlier = editor.clearSides();

        showUndoMessage({
            message: both
                ? 'The front and reverse were cleared.'
                : `The ${front !== null ? 'front' : 'reverse'} was cleared.`,
            undoLabel: 'Put it back',
            onUndo: () => editor.restoreSides(earlier),
        });
    };

    return (
        <section
            id="artwork-turn-it-over"
            data-field="turn-it-over"
            aria-labelledby="artwork-turn-it-over-heading"
            className="grid gap-4 rounded-xl border border-border p-5"
        >
            <div className="grid gap-1">
                <h3
                    id="artwork-turn-it-over-heading"
                    className="text-lg font-semibold"
                >
                    Turn it over
                </h3>
                <p className="max-w-prose text-base text-muted-foreground">
                    The home page shows one piece from both sides, a different
                    piece at each visit. To add this piece, choose its front and
                    its reverse under its photos.
                </p>
            </div>

            {values.photos.length < 2 && !one && !both ? (
                <p
                    data-slot="turn-it-over-none"
                    className="max-w-prose text-base"
                >
                    It takes two photos: one of each side.
                </p>
            ) : (
                <div
                    role="status"
                    data-slot="turn-it-over-chosen"
                    data-chosen={both ? 'both' : one ? 'one' : 'none'}
                    className="grid max-w-prose gap-2 text-base"
                >
                    {both && (
                        <p className="font-medium">
                            Front: {front}. Reverse: {reverse}.
                        </p>
                    )}
                    {one && (
                        <>
                            <p className="font-medium">
                                {front !== null
                                    ? `Front: ${front}. No reverse yet.`
                                    : `Reverse: ${reverse}. No front yet.`}
                            </p>
                            <p>
                                Press “Use as{' '}
                                {front !== null ? 'reverse' : 'front'}” under
                                the photo of the other side. Until both are
                                chosen, neither is saved.
                                {front !== null &&
                                    ' If this photo is the reverse, press “Front” again to change it.'}
                            </p>
                        </>
                    )}
                    {!one && !both && (
                        <p>
                            Nothing chosen. Press “Turn it over” under the photo
                            of the front.
                        </p>
                    )}
                </div>
            )}

            {both && !saved && onSite && (
                <p
                    data-slot="turn-it-over-status"
                    className="w-fit rounded-full border border-border bg-muted px-3 py-1 text-sm font-medium"
                >
                    Not on the site until you save
                </p>
            )}

            {both && saved && state?.chosen && (
                <p
                    data-slot="turn-it-over-status"
                    data-on-home-page={state.on_home_page || undefined}
                    className="max-w-prose text-base text-muted-foreground"
                >
                    {state.on_home_page
                        ? state.pieces === 1
                            ? 'This is the one piece the home page has to show there.'
                            : `The home page chooses from ${state.pieces} pieces, and this is one of them.`
                        : onSite
                          ? 'The home page cannot show it yet: one of the two photos is still being prepared, or is used for the thumbnail only.'
                          : 'The home page can show it once the piece is on the site.'}
                </p>
            )}

            {(one || both) && (
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        onClick={clear}
                    >
                        <Trash2 aria-hidden="true" />
                        {both
                            ? 'Clear front and reverse'
                            : `Clear the ${front !== null ? 'front' : 'reverse'}`}
                    </Button>
                </div>
            )}
        </section>
    );
}
