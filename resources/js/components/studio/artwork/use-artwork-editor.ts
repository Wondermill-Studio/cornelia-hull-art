import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import type { UploadTask as Task } from '@/components/studio/photos/use-photo-uploads';
import { showUndoMessage } from '@/components/studio/undo-message';
import { useClearWhenResolved } from '@/hooks/use-clear-when-resolved';
import { useRecordSaver } from '@/hooks/use-record-saver';
import { cents, priceProblem } from '@/lib/price';
import { discardRefusal } from '@/lib/saving/discard-refusal';
import type { ActionResult } from '@/lib/saving/save-queue';
import type { RecordState } from '@/lib/saving/transport';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import { refit } from '@/lib/thumbnail/crop';
import {
    archive,
    discard,
    index as artworkIndex,
    moveToTrash,
    publish,
    restore,
    save,
    unpublish,
} from '@/routes/studio/artwork';
import { index as photosIndex, tryAgain } from '@/routes/studio/artwork/photos';
import { FIELD_IDS, fieldOfError, sectionOf } from './sections';
import { useListedPhotos } from './use-listed-photos';
export type { DuplicateQuestion } from './use-listed-photos';
import type {
    ArtworkField,
    ArtworkRecord,
    ArtworkValues,
    PieceProps,
    PrintRow,
    ThumbnailValue,
} from './types';

/**
 * Files chosen on the wizard's first step before the piece existed: the
 * wizard makes the draft (a visit), and the editor of the new piece picks
 * them up here and sends them. Kept in memory only, for that one visit:
 * the wizard names the piece the visit led to (handedOffTo) once it knows,
 * and forgets them when the visit ends anywhere else (forgetHandedOffFiles),
 * so they can never be sent to another piece.
 */
let handedOff: { files: File[]; pieceId: number | null } | null = null;

export function handOffFiles(files: File[]): void {
    handedOff = files.length > 0 ? { files, pieceId: null } : null;
}

/** The visit led to this piece: only its editor may take the files. */
export function handedOffTo(pieceId: number): void {
    if (handedOff && handedOff.pieceId === null) {
        handedOff.pieceId = pieceId;
    }
}

export function forgetHandedOffFiles(): void {
    handedOff = null;
}

function takeHandedOffFiles(pieceId: number): File[] {
    if (
        !handedOff ||
        (handedOff.pieceId !== null && handedOff.pieceId !== pieceId)
    ) {
        return [];
    }

    const { files } = handedOff;
    handedOff = null;

    return files;
}

/**
 * New print rows get the numbers the server gave them as soon as a save
 * is stored, so they are never matched by their size again.
 */
function numberNewPrints(
    sent: ArtworkValues,
    stored: RecordState<ArtworkValues>,
): ((values: ArtworkValues) => ArtworkValues) | null {
    const storedRows = stored.values.prints;
    const numbers = new Map<string, number>();

    if (storedRows.length !== sent.prints.length) {
        return null;
    }

    sent.prints.forEach((row, at) => {
        const storedRow = storedRows[at];

        if (
            row.id === null &&
            row.key &&
            storedRow?.id &&
            storedRow.label === row.label.trim()
        ) {
            numbers.set(row.key, storedRow.id);
        }
    });

    if (numbers.size === 0) {
        return null;
    }

    return (values) => ({
        ...values,
        prints: values.prints.map((row) =>
            row.id === null && row.key && numbers.has(row.key)
                ? { ...row, id: numbers.get(row.key) ?? null }
                : row,
        ),
    });
}

/**
 * A replacement that a save has carried out is an ordinary photo of the
 * piece from then on: `replaces` is forgotten, so the photo is no longer
 * shown as waiting for Save, and no later save asks for the swap again.
 * Carried out means the stored piece lists the new photo and no longer the
 * one it replaced (on a piece on the site, a new photo is listed only once
 * a Save has taken it).
 */
function settleReplacements(
    sent: ArtworkValues,
    stored: RecordState<ArtworkValues>,
): ((values: ArtworkValues) => ArtworkValues) | null {
    const live = new Set(stored.values.photos.map((item) => item.id));
    const done = new Map<number, number>();

    for (const item of sent.photos) {
        if (
            item.replaces !== null &&
            live.has(item.id) &&
            !live.has(item.replaces)
        ) {
            done.set(item.id, item.replaces);
        }
    }

    if (done.size === 0) {
        return null;
    }

    return (values) => ({
        ...values,
        photos: values.photos.map((item) =>
            item.replaces !== null && done.get(item.id) === item.replaces
                ? { ...item, replaces: null }
                : item,
        ),
    });
}

/** What a stored save tells the editor about the values it sent. */
function learnFromSave(
    sent: ArtworkValues,
    stored: RecordState<ArtworkValues>,
): ((values: ArtworkValues) => ArtworkValues) | null {
    const changes = [
        numberNewPrints(sent, stored),
        settleReplacements(sent, stored),
    ].filter((change) => change !== null);

    return changes.length === 0
        ? null
        : (values) => changes.reduce((next, change) => change(next), values);
}

/** One file on its way to the piece. */
export type UploadTask = Task;

/** A line of "what is still missing" before the piece can go on the site. */
export type Missing = {
    key: string;
    text: string;
    field: ArtworkField;
    targetId: string;
};

function refusal(result: ActionResult, fallback: string): string {
    if (result.ok) {
        return '';
    }

    switch (result.reason) {
        case 'invalid':
            return result.message ?? fallback;
        case 'offline':
            return 'The studio could not be reached. It will keep trying.';
        case 'signed-out':
            return 'You were signed out. Sign in again, then try once more.';
        case 'conflict':
            return 'This piece was changed somewhere else.';
        case 'unsaved':
            return 'Your latest changes are not saved yet, so nothing else was done.';
        default:
            return fallback;
    }
}

/**
 * The state and the actions of one piece's editor, shared by the edit form
 * and the wizard (plan section 7: one form state, one data contract, one
 * save behaviour). Built on the studio's save queue (useRecordSaver): a draft
 * saves itself; a piece on the site waits for Save changes.
 *
 * Photographs are sent one file at a time, outside the save queue
 * (lib/photos/upload.ts), and join the piece's list when the server has
 * confirmed each one. Their sizes are asked after until they are ready.
 */
export function useArtworkEditor(piece: PieceProps) {
    const { auth } = usePage().props;
    const userId = auth.user.id;
    // Photos on their way: leaving is not settled while there are any.
    const sendingPhotos = useRef(0);
    const saver = useRecordSaver<ArtworkValues>({
        record: { type: 'artwork', id: piece.id },
        noun: 'piece',
        initial: piece,
        saveUrl: save.url(piece.id),
        modeFor: (record) =>
            record.status === 'published' ? 'manual' : 'auto',
        discardUrl: discard.url(piece.id),
        uploads: { count: sendingPhotos, noun: 'photo' },
        afterSaved: learnFromSave,
    });

    const record = saver.record as ArtworkRecord;
    const { values } = saver;
    const status = record.status;
    const onSite = status === 'published';

    // ---- Photographs (shared with a series' editor) ----------------------

    const listed = useListedPhotos<ArtworkValues>({
        saver,
        details: record.photo_details,
        userId,
        photosUrl: photosIndex.url(piece.id),
        tryAgainUrl: (id) => tryAgain.url({ artwork: piece.id, photo: id }),
        duplicateQuestion: 'This piece already has this photo. Keep both?',
        sending: sendingPhotos,
    });
    const {
        photos,
        known,
        busyUploads,
        duplicate,
        movePhoto,
        setPhotoText,
        removePhoto,
        restorePhoto,
        removed,
        waiting,
    } = listed;
    const { detailOf, previews, uploads, addFiles } = photos;

    // Files chosen before the piece existed (the wizard's first step).
    useEffect(() => {
        const files = takeHandedOffFiles(piece.id);

        if (files.length > 0) {
            addFiles(files);
        }
    }, [addFiles, piece.id]);

    // ---- Thumbnail -------------------------------------------------------

    const setThumbnail = (thumbnail: ThumbnailValue | null) =>
        saver.setValues((current) => ({ ...current, thumbnail }));

    // The photograph the thumbnail is cut from was replaced: the thumbnail
    // goes to the new photograph with it, the same part of the picture
    // brought back to its proportions, and she is asked to look at it.
    // Like the replacement itself, it reaches the site only at Save.
    const [thumbnailMoved, setThumbnailMoved] = useState(false);
    const sourceId = values.thumbnail?.photo_id ?? null;
    const replacement =
        sourceId === null
            ? undefined
            : values.photos.find((item) => item.replaces === sourceId);
    const replacementId = replacement?.id ?? null;

    useEffect(() => {
        if (replacementId === null) {
            return;
        }

        const size = known.get(replacementId);

        saver.setValues((current) => {
            const thumbnail = current.thumbnail;
            const item = current.photos.find(
                (photo) => photo.id === replacementId,
            );

            if (!thumbnail || !item || item.replaces !== thumbnail.photo_id) {
                return current;
            }

            return {
                ...current,
                thumbnail: {
                    ...thumbnail,
                    photo_id: replacementId,
                    crop:
                        size && size.width > 0 && size.height > 0
                            ? refit(thumbnail.crop, thumbnail.preset, size)
                            : thumbnail.crop,
                },
            };
        });
        setThumbnailMoved(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [replacementId]);

    // ---- Prints ----------------------------------------------------------

    const setPrints = (change: (prints: PrintRow[]) => PrintRow[]) =>
        saver.setValues((current) => ({
            ...current,
            prints: change(current.prints),
        }));

    // ---- What is missing before it can go on the site ------------------

    const missing: Missing[] = [];

    if (busyUploads > 0) {
        missing.push({
            key: 'uploads',
            text:
                busyUploads === 1
                    ? 'A photo is still being sent. Wait until it has arrived.'
                    : `${busyUploads} photos are still being sent. Wait until they have arrived.`,
            field: 'photos',
            targetId: FIELD_IDS.photos,
        });
    }

    if (values.photos.length === 0) {
        missing.push({
            key: 'photos',
            text: 'Add at least one photo of the piece.',
            field: 'photos',
            targetId: FIELD_IDS.photos,
        });
    } else if (
        !values.photos.some((item) => {
            const photo = known.get(item.id);

            return photo !== undefined && Object.keys(photo.sizes).length > 0;
        })
    ) {
        missing.push({
            key: 'photos-ready',
            text: 'Wait until at least one photo is ready (it says “Preparing…” until then).',
            field: 'photos',
            targetId: FIELD_IDS.photos,
        });
    }

    values.photos.forEach((item, index) => {
        if (item.alt_text.trim() === '') {
            missing.push({
                key: `alt-${item.id}`,
                text: `Describe photo ${index + 1} for people who cannot see it.`,
                field: 'photos',
                targetId: `photo-${item.id}-alt`,
            });
        }
    });

    if (values.title.trim() === '') {
        missing.push({
            key: 'title',
            text: 'Give the piece a title.',
            field: 'title',
            targetId: FIELD_IDS.title,
        });
    }

    if (values.category_id === null) {
        missing.push({
            key: 'collection',
            text: 'Choose which collection the piece belongs to.',
            field: 'category_id',
            targetId: FIELD_IDS.category_id,
        });
    }

    // As the server checks it: a price it would refuse, or did refuse, is
    // as missing as none.
    if (
        values.availability === 'available' &&
        values.sales_method === 'fixed_price'
    ) {
        const text =
            values.price.trim() === ''
                ? 'Give a price, because the piece is marked Available.'
                : (priceProblem(
                      values.price,
                      'The price must be a number, such as 120.',
                  ) ??
                  (cents(values.price) === 0
                      ? 'Give a price above 0, because the piece is marked Available.'
                      : (saver.errors.price ?? null)));

        if (text !== null) {
            missing.push({
                key: 'price',
                text,
                field: 'price',
                targetId: FIELD_IDS.price,
            });
        }
    }

    // ---- Explicit actions ------------------------------------------------

    // What an action answered when it was refused. A refused "Put on the
    // site" is told apart: the screens answer it in the "Before it can go
    // on the site" box, not in a message of its own.
    const [message, setMessageText] = useState<string | null>(null);
    const [publishRefused, setPublishRefused] = useState(false);
    const [working, setWorking] = useState(false);
    const setMessage = (next: string | null) => {
        setPublishRefused(false);
        setMessageText(next);
    };

    // Put right, the refusal has nothing left to say.
    useClearWhenResolved(
        message,
        Object.keys(saver.errors).length +
            (publishRefused ? missing.length : 0),
        () => setMessage(null),
    );

    const title = (record.values.title || '').trim() || 'Untitled piece';

    const run = async (url: string, fallback: string) => {
        setWorking(true);
        setMessage(null);
        const result = await saver.action(url);
        setWorking(false);

        if (!result.ok) {
            setMessage(refusal(result, fallback));
        }

        return result.ok;
    };

    /** With `quiet`, the caller says so itself (the wizard leaves the screen). */
    const putOnSite = async ({ quiet = false }: { quiet?: boolean } = {}) => {
        const ok = await run(
            publish.url(piece.id),
            'The piece can’t go on the site yet.',
        );
        setPublishRefused(!ok);

        if (ok && !quiet) {
            const name =
                (saver.record.values.title || '').trim() || 'The piece';
            showUndoMessage({
                message: `“${name}” is on the site now.`,
                undoLabel: 'Take it off again',
                onUndo: () =>
                    void run(
                        unpublish.url(piece.id),
                        'The piece is still on the site.',
                    ),
            });
        }

        return ok;
    };

    const takeOffSite = async () => {
        if (
            await run(
                unpublish.url(piece.id),
                'The piece is still on the site.',
            )
        ) {
            showUndoMessage({
                message:
                    'The piece was taken off the site. It is a draft again.',
                undoLabel: 'Put it back',
                onUndo: () => void putOnSite(),
            });
        }
    };

    const hide = async () => {
        if (
            await run(archive.url(piece.id), 'The piece is still on the site.')
        ) {
            showUndoMessage({
                message:
                    'The piece is hidden. It is kept here, but not on the site.',
                undoLabel: 'Put it back',
                onUndo: () => void putOnSite(),
            });
        }
    };

    /**
     * A piece on the site: back to what is on the site, here and there. The
     * server is asked first to let go of photos added since the last Save;
     * if it did not, her changes are put back as they were and she is told.
     */
    const discardChanges = async () => {
        // Her changes leave the editor first, so asking the server cannot
        // save them on the way (an action saves what is waiting).
        const discarded = saver.discard();
        setMessage(null);
        const result = await saver.action(discard.url(piece.id));

        if (!result.ok) {
            saver.setValues(discarded);
            setMessage(discardRefusal(result, 'piece'));

            return;
        }

        photos.forgetFinishedUploads();

        showUndoMessage({
            message:
                'Your changes were discarded. The piece on the site is as it was.',
            undoLabel: 'Bring them back',
            onUndo: () => saver.setValues(discarded),
        });
    };

    const trash = async () => {
        setMessage(null);

        // A draft saves what she typed first, so nothing is held back.
        if (!(await saver.flush())) {
            setMessage(
                'Your latest changes are not saved yet, so the piece was not moved to the trash.',
            );

            return;
        }

        const sent = submission();

        // Settles when the server has answered, so the dialog that asked
        // can wait with it (ConfirmDialog).
        await new Promise<void>((answered) => {
            router.delete(moveToTrash.url(piece.id), {
                headers: sent.headers,
                onFinish: () => answered(),
                onSuccess: () => {
                    if (!sent.confirmed()) {
                        toast.error(ACTION_NOT_CONFIRMED);

                        return;
                    }

                    showUndoMessage({
                        message: `“${title}” was moved to the trash.`,
                        onUndo: () => {
                            const back = submission();
                            router.post(
                                restore.url(piece.id),
                                {},
                                {
                                    headers: back.headers,
                                    preserveScroll: true,
                                    onSuccess: () => {
                                        if (back.confirmed()) {
                                            toast.success(
                                                `“${title}” is back with your pieces.`,
                                            );
                                        } else {
                                            toast.error(ACTION_NOT_CONFIRMED);
                                        }
                                    },
                                },
                            );
                        },
                    });
                },
            });
        });
    };

    /** Saves a draft, then goes to the list. */
    const finishLater = async () => {
        setMessage(null);

        if (!(await saver.flush())) {
            setMessage(
                'Your latest changes are not saved yet. They are kept in this browser; try again in a moment.',
            );

            return;
        }

        router.visit(artworkIndex.url(), {
            onSuccess: () =>
                toast.success(
                    `“${title}” is saved as a draft. You can finish it at any time.`,
                ),
        });
    };

    /** Moves to a field, opening what hides it, after a refusal. */
    const errorFields = Object.keys(saver.errors).map(fieldOfError);

    return {
        saver,
        piece,
        record,
        values,
        status,
        onSite,
        title,
        detailOf,
        previews,
        uploads,
        addFiles,
        uploadControls: photos.controls,
        cancelUpload: photos.cancelUpload,
        retryUpload: photos.retryUpload,
        dismissUpload: photos.dismissUpload,
        tryAgainSizes: photos.tryAgainSizes,
        duplicate,
        answerDuplicate: listed.answerDuplicate,
        movePhoto,
        setPhotoText,
        removePhoto,
        restorePhoto,
        removed,
        waiting,
        setPrints,
        userId,
        setThumbnail,
        thumbnailMoved,
        thumbnailChecked: () => setThumbnailMoved(false),
        missing,
        message,
        /** The same words, only when they answer "Put on the site". */
        publishRefusal: publishRefused ? message : null,
        setMessage,
        working,
        putOnSite,
        takeOffSite,
        hide,
        discardChanges,
        trash,
        finishLater,
        errorFields,
        sectionOf,
    };
}

export type ArtworkEditor = ReturnType<typeof useArtworkEditor>;
