import { Check } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ConfirmDialog, CoverPicture } from '@/components/studio';
import { studioHeaders } from '@/components/studio/photos/use-photo-uploads';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { show, update } from '@/routes/studio/artwork/collection-cover';
import type { CoverPiece } from '@/types';
import type { ArtworkEditor } from './use-artwork-editor';

/** Where the piece stands with its collection's cover now (CollectionCovers::forPiece()). */
type CoverQuestion = {
    collection: { id: number; name: string };
    on_home_page: boolean;
    is_cover: boolean;
    /** The choice she is asked about, sent back with her answer. */
    seen: number | null;
    /** The piece that stands for the collection now, chosen or not. */
    current: (CoverPiece & { chosen: boolean }) | null;
    asleep: { title: string; reason: string } | null;
    /** Why the piece cannot be chosen, in words. */
    refusal: string | null;
};

const NOT_REACHED = 'The studio could not be reached. Please try again.';

/**
 * "Make this the collection's cover" (D-305): the choice that is made in
 * Site settings, from the piece itself. It changes the collection and not
 * the piece, at once, so it has no part in the piece's saving: unsaved
 * changes stay unsaved and the piece's version is as it was.
 *
 * What the cover is now is asked for when she presses, shown with its
 * picture, and sent back with her answer: if it is another by then,
 * nothing is changed and she is told.
 *
 * Offered for a piece on the site only. Its collection is the stored one,
 * so a collection just chosen here has to be saved first.
 */
export function CollectionCoverField({ editor }: { editor: ArtworkEditor }) {
    const { collectionCover: state, onSite, userId } = editor;
    const [asking, setAsking] = useState(false);
    const [question, setQuestion] = useState<CoverQuestion | null>(null);
    const [open, setOpen] = useState(false);

    if (
        !state?.collection ||
        (!state.is_cover && !(onSite && state.can_choose))
    ) {
        return null;
    }

    const name = state.collection.name;
    const moved = editor.values.category_id !== state.collection.id;
    const can = !state.is_cover && !moved && !asking;

    const request = async (
        url: string,
        answer?: Record<string, number | null>,
    ): Promise<{
        status: number;
        cover: CoverQuestion | null;
        message?: string;
    }> => {
        const response = await fetch(url, {
            method: answer ? 'PUT' : 'GET',
            headers: {
                ...studioHeaders(userId),
                'Content-Type': 'application/json',
            },
            body: answer && JSON.stringify(answer),
            credentials: 'same-origin',
            redirect: 'manual',
        });
        const body = (await response.json().catch(() => null)) as {
            cover?: CoverQuestion | null;
            message?: string;
        } | null;

        return {
            status: response.status,
            cover: body?.cover ?? null,
            message: body?.message,
        };
    };

    /** What the server says now, for the flag and the words here. */
    const learn = (cover: CoverQuestion) =>
        editor.setCollectionCover({
            ...state,
            collection: cover.collection,
            is_cover: cover.is_cover,
            in_use: cover.is_cover && cover.refusal === null,
        });

    const ask = async () => {
        setAsking(true);

        try {
            const { status, cover, message } = await request(
                show.url(editor.piece.id),
            );

            if (status !== 200 || !cover) {
                toast.error(message || NOT_REACHED);
            } else if (cover.is_cover) {
                learn(cover);
                toast.success(
                    `This piece is already the cover of “${cover.collection.name}”.`,
                );
            } else if (cover.refusal) {
                toast.error(cover.refusal);
            } else {
                setQuestion(cover);
                setOpen(true);
            }
        } catch {
            toast.error(NOT_REACHED);
        } finally {
            setAsking(false);
        }
    };

    const confirm = async () => {
        if (!question) {
            return;
        }

        try {
            const { status, cover, message } = await request(
                update.url(editor.piece.id),
                { collection: question.collection.id, seen: question.seen },
            );

            if (cover && (status === 200 || status === 409)) {
                learn(cover);
            }

            if (status === 200 && cover) {
                toast.success(
                    `This piece is the cover of “${cover.collection.name}” now.`,
                );
            } else if (status === 409) {
                toast.error(
                    'The cover or the collection was changed somewhere else meanwhile, so nothing was done here. Press the button again to see how it is now.',
                );
            } else {
                toast.error(message || NOT_REACHED);
            }
        } catch {
            toast.error(NOT_REACHED);
        }
    };

    return (
        <div
            data-slot="collection-cover-field"
            className="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 [&_[data-slot=button]]:text-base"
        >
            <p
                id="artwork-cover-hint"
                className={cn(
                    'min-w-0 flex-[1_1_16rem] text-base',
                    !state.is_cover && 'text-muted-foreground',
                )}
            >
                {state.is_cover && moved
                    ? `This piece is the cover of “${name}”. Once you save the change of collection, the piece that was added first to “${name}” becomes its cover.`
                    : state.is_cover
                      ? `This piece is the cover of “${name}”.${state.in_use ? '' : ' Visitors can’t see the piece now, so the first piece of the collection is shown until they can.'}`
                      : moved
                        ? 'Save the change of collection first. Then this piece can be made its cover.'
                        : `The cover is the picture that stands for “${name}” on the home page.`}
            </p>
            {/* Stays in its place once the piece is the cover, so that the
                focus has somewhere to come back to from the question; and
                is never `disabled`, which would drop it. */}
            {state.can_choose && (
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    aria-disabled={!can || undefined}
                    aria-busy={asking || undefined}
                    aria-describedby="artwork-cover-hint"
                    className="aria-disabled:cursor-default aria-disabled:opacity-60"
                    onClick={() => {
                        if (can) {
                            void ask();
                        }
                    }}
                >
                    {asking && <Spinner />}
                    {state.is_cover && <Check aria-hidden="true" />}
                    {state.is_cover
                        ? 'The collection’s cover'
                        : 'Make this the collection’s cover'}
                </Button>
            )}

            {question && (
                <ConfirmDialog
                    open={open}
                    onOpenChange={setOpen}
                    title={
                        question.current?.chosen
                            ? `Replace the cover of “${question.collection.name}”?`
                            : `Make this piece the cover of “${question.collection.name}”?`
                    }
                    description={
                        <>
                            {describe(question, editor)}
                            {!question.on_home_page &&
                                ' This collection is not shown on the home page now, and this does not change that.'}
                        </>
                    }
                    confirmLabel={
                        question.current?.chosen
                            ? 'Replace the cover'
                            : 'Make it the cover'
                    }
                    onConfirm={confirm}
                >
                    {question.current && (
                        <div
                            data-slot="current-cover"
                            className="flex items-center gap-4 rounded-lg border border-border p-3"
                        >
                            <CoverPicture
                                piece={question.current}
                                className="size-16"
                            />
                            <p className="min-w-0 text-base break-words">
                                <span className="block text-muted-foreground">
                                    {question.current.chosen
                                        ? 'The cover now'
                                        : 'Shown now, as the first piece'}
                                </span>
                                <span className="font-medium">
                                    {question.current.title}
                                </span>
                            </p>
                        </div>
                    )}
                </ConfirmDialog>
            )}
        </div>
    );
}

/** What saying yes does, for each way things can stand. */
function describe(
    { current, asleep }: CoverQuestion,
    { title, piece }: ArtworkEditor,
): string {
    if (current?.chosen) {
        return `“${title}” will take the place of “${current.title}” as the cover. “${current.title}” stays in the collection and on the site.`;
    }

    if (asleep) {
        return `You chose “${asleep.title}” before, which ${asleep.reason}. “${title}” will be the cover instead.`;
    }

    if (current?.id === piece.id) {
        return `No cover has been chosen, and “${title}” is shown because it is the first piece. Choosing it keeps it the cover when the order changes.`;
    }

    return `No cover has been chosen, so the first piece of the collection is shown. “${title}” will be shown instead.`;
}
