import { CircleAlert, Crop as CropIcon, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { TOUCH } from '@/components/studio/photos/photo-parts';
import { studioHeaders } from '@/components/studio/photos/use-photo-uploads';
import { showUndoMessage } from '@/components/studio/undo-message';
import { Button } from '@/components/ui/button';
import { cropRatio, largest } from '@/lib/thumbnail/crop';
import type { Crop } from '@/lib/thumbnail/crop';
import { maskStyle } from '@/lib/thumbnail/mask';
import type { ThumbnailMask } from '@/lib/thumbnail/mask';
import { PhotosField } from './photos-field';
import type { PhotoLimits } from './photos-field';
import { FIELD_IDS } from './sections';
import { ThumbnailEditor } from './thumbnail-editor';
import type { ThumbnailDraft } from './thumbnail-editor';
import { PhotoSideAction, TurnItOverPanel } from './turn-it-over-field';
import type { PhotoItem, ThumbnailState, ThumbnailValue } from './types';
import type { ArtworkEditor } from './use-artwork-editor';

type Source = { src: string; alt: string; width: number; height: number };

/**
 * A piece's photographs with its thumbnail: under each photo "Use as
 * thumbnail" (or, on the one it is cut from, "Edit thumbnail"), and after
 * the list what the thumbnail is now, with Edit, Remove and "Leave this
 * photo out of the piece's photos". Beside each thumbnail button, and in
 * a panel of its own after the thumbnail's, the piece's front and reverse
 * for the home page's "Turn it over" (turn-it-over-field.tsx).
 *
 * The thumbnail is one more field of the piece (`values.thumbnail`): a
 * draft saves it by itself, a piece on the site at Save changes, and
 * Discard changes puts it back. Nothing here changes a photograph: the
 * thumbnail is a note of which part of one to show in lists
 * (docs/plans/thumbnail-authoring.md).
 */
export function PhotosWithThumbnail({
    editor,
    limits,
    suggestions,
}: {
    editor: ArtworkEditor;
    limits: PhotoLimits;
    suggestions: string[];
}) {
    const { values } = editor;
    const thumbnail = values.thumbnail;
    // The photograph whose thumbnail is being edited, and what it opened with.
    const [editing, setEditing] = useState<{
        photoId: number;
        initial: ThumbnailDraft;
    } | null>(null);

    /** What the studio can show of a photograph, once it can show anything. */
    const sourceOf = (id: number, alt = ''): Source | null => {
        const detail = editor.detailOf(id);
        const made = detail?.sizes.gallery ?? detail?.sizes.thumbnail;
        const src = made?.url ?? editor.previews[id] ?? null;

        return src && detail && detail.width > 0 && detail.height > 0
            ? { src, alt, width: detail.width, height: detail.height }
            : null;
    };

    const open = (photoId: number) => {
        const source = sourceOf(photoId);

        if (!source) {
            return;
        }

        editor.thumbnailChecked();
        setEditing({
            photoId,
            initial:
                thumbnail && thumbnail.photo_id === photoId
                    ? {
                          crop: thumbnail.crop,
                          preset: thumbnail.preset,
                          mask: thumbnail.mask,
                      }
                    : {
                          crop: largest('square', source),
                          preset: 'square',
                          mask: thumbnail?.mask ?? null,
                      },
        });
    };

    const editingSource = editing
        ? sourceOf(
              editing.photoId,
              values.photos.find((item) => item.id === editing.photoId)
                  ?.alt_text ?? '',
          )
        : null;

    return (
        <div className="grid gap-6">
            <PhotosField
                editor={editor}
                limits={limits}
                suggestions={suggestions}
                extra={(item, index) => (
                    <div
                        data-slot="photo-uses"
                        className="flex flex-wrap items-center gap-x-2 gap-y-3"
                    >
                        <PhotoThumbnailAction
                            item={item}
                            index={index}
                            thumbnail={thumbnail}
                            ready={sourceOf(item.id) !== null}
                            onOpen={() => open(item.id)}
                        />
                        <PhotoSideAction
                            item={item}
                            index={index}
                            editor={editor}
                        />
                    </div>
                )}
            />

            <ThumbnailPanel
                editor={editor}
                source={thumbnail ? sourceOf(thumbnail.photo_id) : null}
                onEdit={() => thumbnail && open(thumbnail.photo_id)}
            />

            <TurnItOverPanel editor={editor} />

            {editing && editingSource && (
                <ThumbnailEditor
                    key={editing.photoId}
                    open
                    photo={editingSource}
                    initial={editing.initial}
                    onCancel={() => setEditing(null)}
                    onUse={(draft) => {
                        editor.setThumbnail({
                            photo_id: editing.photoId,
                            crop: draft.crop,
                            preset: draft.preset,
                            mask: draft.mask,
                            hides_source:
                                thumbnail?.photo_id === editing.photoId
                                    ? thumbnail.hides_source
                                    : false,
                        });
                        setEditing(null);
                    }}
                />
            )}
        </div>
    );
}

/** Under one photograph: make it the thumbnail, or edit the one cut from it. */
function PhotoThumbnailAction({
    item,
    index,
    thumbnail,
    ready,
    onOpen,
}: {
    item: PhotoItem;
    index: number;
    thumbnail: ThumbnailValue | null;
    ready: boolean;
    onOpen: () => void;
}) {
    const isSource = thumbnail?.photo_id === item.id;

    return (
        <div
            data-slot="photo-thumbnail-action"
            className="flex flex-wrap items-center gap-x-2 gap-y-3"
        >
            {isSource && (
                <span className="rounded-full border border-border bg-muted px-3 py-1 text-sm font-medium">
                    {thumbnail.hides_source
                        ? 'Thumbnail only: left out of the piece’s photos'
                        : 'Thumbnail cut from this photo'}
                </span>
            )}
            <Button
                type="button"
                variant="outline"
                className={TOUCH}
                disabled={!ready}
                aria-label={`${isSource ? 'Edit thumbnail' : 'Use as thumbnail'}: photo ${index + 1}`}
                onClick={onOpen}
            >
                <CropIcon aria-hidden="true" />
                {isSource ? 'Edit thumbnail' : 'Use as thumbnail'}
            </Button>
        </div>
    );
}

/** The thumbnail as it will look: the photograph placed behind a frame of the crop's shape. */
function ThumbnailPicture({
    source,
    crop,
    mask,
}: {
    source: Source;
    crop: Crop;
    mask: ThumbnailMask | null;
}) {
    const ratio = cropRatio(crop, source);

    return (
        <div
            data-slot="thumbnail-picture"
            className="relative shrink-0 overflow-hidden bg-muted"
            style={{
                aspectRatio: String(ratio),
                width: `min(100%, 11rem, calc(11rem * ${ratio}))`,
                ...maskStyle(mask),
            }}
        >
            <img
                src={source.src}
                alt=""
                className="absolute max-w-none"
                style={{
                    width: `${100 / crop.width}%`,
                    height: `${100 / crop.height}%`,
                    left: `${(-crop.x / crop.width) * 100}%`,
                    top: `${(-crop.y / crop.height) * 100}%`,
                }}
            />
        </div>
    );
}

const WAITING: ThumbnailState['state'][] = ['pending', 'regenerating'];

/**
 * How the saved thumbnail's files stand, asked again every little while
 * for as long as they are being made.
 */
function useThumbnailState(editor: ArtworkEditor): {
    state: ThumbnailState | null;
    tryAgain: () => Promise<void>;
} {
    const userId = editor.userId;
    const stored = editor.record.thumbnail_state ?? null;
    const [asked, setAsked] = useState<{
        of: ThumbnailState;
        now: ThumbnailState;
    } | null>(null);
    const state = asked && asked.of === stored ? asked.now : stored;

    useEffect(() => {
        if (!stored || !state || !WAITING.includes(state.state)) {
            return;
        }

        const timer = window.setTimeout(() => {
            fetch(stored.status_url, {
                headers: studioHeaders(userId),
                credentials: 'same-origin',
                redirect: 'manual',
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((body: { thumbnail_state?: ThumbnailState } | null) => {
                    // Unanswered: the same again, which asks once more.
                    setAsked({
                        of: stored,
                        now: body?.thumbnail_state ?? { ...state },
                    });
                })
                .catch(() => setAsked({ of: stored, now: { ...state } }));
        }, 1500);

        return () => window.clearTimeout(timer);
    }, [stored, state, userId]);

    const tryAgain = async () => {
        if (!stored) {
            return;
        }

        try {
            const response = await fetch(stored.try_again_url, {
                method: 'POST',
                headers: studioHeaders(userId),
                credentials: 'same-origin',
                redirect: 'manual',
            });
            const body = (await response.json().catch(() => null)) as {
                thumbnail_state?: ThumbnailState;
                message?: string;
            } | null;

            if (response.ok && body?.thumbnail_state) {
                setAsked({ of: stored, now: body.thumbnail_state });
                toast.success('The thumbnail is being made again.');
            } else {
                toast.error(
                    body?.message ?? 'That did not work. Please try again.',
                );
            }
        } catch {
            toast.error('The studio could not be reached. Please try again.');
        }
    };

    return { state, tryAgain };
}

/** What the thumbnail is now, and what can be done about it. */
function ThumbnailPanel({
    editor,
    source,
    onEdit,
}: {
    editor: ArtworkEditor;
    source: Source | null;
    onEdit: () => void;
}) {
    const { values, saver, onSite } = editor;
    const thumbnail = values.thumbnail;
    const { state, tryAgain } = useThumbnailState(editor);
    const error = Object.entries(saver.errors).find(
        ([key]) => key === 'thumbnail' || key.startsWith('thumbnail.'),
    )?.[1];
    const position = thumbnail
        ? values.photos.findIndex((item) => item.id === thumbnail.photo_id)
        : -1;
    const unsaved =
        JSON.stringify(thumbnail) !==
        JSON.stringify(editor.record.values.thumbnail ?? null);

    return (
        <section
            id={FIELD_IDS.thumbnail}
            tabIndex={-1}
            data-field="thumbnail"
            aria-labelledby="artwork-thumbnail-heading"
            className="grid gap-4 rounded-xl border border-border p-5 outline-none"
        >
            <div className="grid gap-1">
                <h3
                    id="artwork-thumbnail-heading"
                    className="text-lg font-semibold"
                >
                    Thumbnail
                </h3>
                <p className="max-w-prose text-base text-muted-foreground">
                    The small picture that stands for this piece in the gallery
                    and on the home page. Without one, the first photo is shown
                    there, whole.
                </p>
            </div>

            {error && (
                <p className="flex items-start gap-2 text-base font-medium text-destructive-foreground">
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{error}</span>
                </p>
            )}

            {thumbnail === null ? (
                <p data-slot="thumbnail-none" className="max-w-prose text-base">
                    {values.photos.length === 0
                        ? 'Add a photo first. Then you can choose a part of it to show.'
                        : 'To show a part of a photo instead, press “Use as thumbnail” under that photo.'}
                </p>
            ) : (
                <div className="flex flex-wrap items-start gap-5">
                    {source && position >= 0 && (
                        <ThumbnailPicture
                            source={source}
                            crop={thumbnail.crop}
                            mask={thumbnail.mask}
                        />
                    )}
                    <div className="grid min-w-0 flex-1 basis-64 gap-4">
                        {position >= 0 ? (
                            <p className="text-base">
                                Cut from photo {position + 1}.
                            </p>
                        ) : (
                            <p
                                data-slot="thumbnail-dormant"
                                className="max-w-prose text-base font-medium"
                            >
                                The photo this thumbnail was cut from has been
                                removed, so the site shows the first photo
                                instead. Restore that photo to bring the
                                thumbnail back, choose another photo, or remove
                                the thumbnail.
                            </p>
                        )}

                        {editor.thumbnailMoved && position >= 0 && (
                            <p
                                data-slot="thumbnail-moved"
                                role="status"
                                className="max-w-prose rounded-lg border border-border bg-muted p-3 text-base font-medium"
                            >
                                You replaced the photo the thumbnail was cut
                                from, so it is now cut from the new photo. Press
                                “Edit thumbnail” to check that it still shows
                                what you want.
                            </p>
                        )}

                        <ThumbnailStatus
                            unsaved={unsaved}
                            onSite={onSite}
                            state={state}
                            onTryAgain={() => void tryAgain()}
                        />

                        {position >= 0 && (
                            <label className="flex min-h-12 cursor-pointer items-start gap-3 text-base">
                                <input
                                    type="checkbox"
                                    checked={thumbnail.hides_source}
                                    onChange={(event) =>
                                        editor.setThumbnail({
                                            ...thumbnail,
                                            hides_source: event.target.checked,
                                        })
                                    }
                                    aria-describedby="artwork-thumbnail-hides-hint"
                                    className="mt-1 size-5 shrink-0 accent-primary"
                                />
                                <span>
                                    <span className="font-semibold">
                                        Leave this photo out of the piece’s
                                        photos
                                    </span>
                                    <span
                                        id="artwork-thumbnail-hides-hint"
                                        className="block text-muted-foreground"
                                    >
                                        Visitors see this photo as the thumbnail
                                        only, not on the piece’s page.
                                        {values.photos.length === 1 &&
                                            ' It is the piece’s only photo, so it is still shown on the piece’s own page.'}
                                    </span>
                                </span>
                            </label>
                        )}

                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                className={TOUCH}
                                disabled={position < 0 || source === null}
                                onClick={onEdit}
                            >
                                <CropIcon aria-hidden="true" />
                                Edit thumbnail
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                className={TOUCH}
                                onClick={() => {
                                    // Nothing is deleted by this: it is one
                                    // value of the form, so it can be put
                                    // back exactly, and she is offered that.
                                    const removed = thumbnail;
                                    editor.setThumbnail(null);

                                    if (removed) {
                                        showUndoMessage({
                                            message:
                                                'The thumbnail was removed.',
                                            undoLabel: 'Put it back',
                                            onUndo: () =>
                                                editor.setThumbnail(removed),
                                        });
                                    }
                                }}
                            >
                                <Trash2 aria-hidden="true" />
                                Remove thumbnail
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
}

/** Whether visitors see the thumbnail yet, in a line. */
function ThumbnailStatus({
    unsaved,
    onSite,
    state,
    onTryAgain,
}: {
    unsaved: boolean;
    onSite: boolean;
    state: ThumbnailState | null;
    onTryAgain: () => void;
}) {
    if (unsaved) {
        return onSite ? (
            <p
                data-slot="thumbnail-status"
                className="w-fit rounded-full border border-border bg-muted px-3 py-1 text-sm font-medium"
            >
                Not on the site until you save
            </p>
        ) : null;
    }

    if (!state || state.state === 'none') {
        return null;
    }

    if (state.message) {
        return (
            <div data-slot="thumbnail-status" className="grid gap-2">
                <p className="max-w-prose text-base font-medium text-destructive-foreground">
                    {state.message}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    className={`${TOUCH} w-fit`}
                    onClick={onTryAgain}
                >
                    Try again
                </Button>
            </div>
        );
    }

    return (
        <p
            data-slot="thumbnail-status"
            data-state={state.state}
            role="status"
            className="text-base text-muted-foreground"
        >
            {WAITING.includes(state.state)
                ? 'Preparing the thumbnail…'
                : 'The thumbnail is ready.'}
        </p>
    );
}
