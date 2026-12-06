import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { showUndoMessage } from '@/components/studio/undo-message';
import { useRecordSaver } from '@/hooks/use-record-saver';
import type { StudioPhoto, UploadResult } from '@/lib/photos/upload';
import { uploadPhoto } from '@/lib/photos/upload';
import type { ActionResult } from '@/lib/saving/save-queue';
import { USER_HEADER, xsrfToken } from '@/lib/saving/transport';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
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
import type {
    ArtworkField,
    ArtworkRecord,
    ArtworkValues,
    PhotoItem,
    PieceProps,
    PrintRow,
} from './types';

/**
 * Files chosen on the wizard's first step before the piece existed: the
 * wizard makes the draft (a visit), and the editor of the new piece picks
 * them up here and sends them. Kept in memory only, for that one visit.
 */
let handedOff: File[] | null = null;

export function handOffFiles(files: File[]): void {
    handedOff = files;
}

function takeHandedOffFiles(): File[] {
    const files = handedOff ?? [];
    handedOff = null;

    return files;
}

/** One file on its way to the piece. */
export type UploadTask = {
    key: string;
    file: File;
    /** The browser's own picture of the file, shown at once. */
    preview: string | null;
    /** Kept across retries, so the server never stores it twice. */
    uploadId: string | null;
    /** For Replace: the photograph this one takes the place of. */
    replaces: number | null;
    status: 'waiting' | 'sending' | 'refused' | 'failed' | 'cancelled';
    /** 0 to 1. */
    progress: number;
    /** In her words; for a refusal, the server's. */
    message: string | null;
};

export type DuplicateQuestion = { photoId: number; question: string };

/** A line of "what is still missing" before the piece can go on the site. */
export type Missing = {
    key: string;
    text: string;
    field: ArtworkField;
    targetId: string;
};

const SIZES_IN_PROGRESS = ['pending', 'regenerating'];

function rank(photo: StudioPhoto): number {
    return SIZES_IN_PROGRESS.includes(photo.sizes_state) ? 0 : 1;
}

function newKey(): string {
    return Math.random().toString(36).slice(2) + Date.now().toString(36);
}

/** Headers for the studio's own JSON requests (the photo routes). */
function studioHeaders(userId: number): Record<string, string> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        [USER_HEADER]: String(userId),
    };
    const token = xsrfToken();

    if (token) {
        headers['X-XSRF-TOKEN'] = token;
    }

    return headers;
}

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

function uploadMessage(result: UploadResult): string {
    switch (result.kind) {
        case 'refused':
        case 'not-allowed':
            return (
                result.message ||
                'The studio did not take this photo. Try another copy of it.'
            );
        case 'signed-out':
            return 'You were signed out, so this photo was not added. Sign in again, then press Try again.';
        case 'other-user':
            return 'Someone else is signed in on this computer now, so this photo was not added.';
        case 'cancelled':
            return 'You stopped sending this photo.';
        case 'mismatch':
            return 'This photo did not arrive as it was sent. Press Try again.';
        case 'failed':
            return 'This photo has not arrived yet: the studio could not be reached. Press Try again.';
        default:
            return '';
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
    const saver = useRecordSaver<ArtworkValues>({
        record: { type: 'artwork', id: piece.id },
        noun: 'piece',
        initial: piece,
        saveUrl: save.url(piece.id),
        modeFor: (record) =>
            record.status === 'published' ? 'manual' : 'auto',
        discardUrl: discard.url(piece.id),
    });

    const record = saver.record as ArtworkRecord;
    const { values } = saver;
    const status = record.status;
    const onSite = status === 'published';

    // ---- Photographs: what the server says about each -----------------

    const [fresh, setFresh] = useState<Record<number, StudioPhoto>>({});
    const [previews, setPreviews] = useState<Record<number, string>>({});
    const previewsRef = useRef<string[]>([]);

    const known = useMemo(() => {
        const map = new Map<number, StudioPhoto>();
        const details = record.photo_details;

        for (const photo of [
            ...(details?.removed ?? []),
            ...(details?.photos ?? []),
        ]) {
            map.set(photo.id, photo);
        }

        for (const photo of Object.values(fresh)) {
            const stored = map.get(photo.id);

            if (!stored || rank(photo) > rank(stored)) {
                map.set(photo.id, {
                    ...photo,
                    // Where it stands comes from the stored record.
                    standing: stored?.standing ?? photo.standing,
                });
            }
        }

        return map;
    }, [record.photo_details, fresh]);

    const detailOf = useCallback(
        (id: number): StudioPhoto | null => known.get(id) ?? null,
        [known],
    );

    // ---- Uploads ---------------------------------------------------------

    const [uploads, setUploads] = useState<UploadTask[]>([]);
    const controllers = useRef(new Map<string, AbortController>());
    const [duplicate, setDuplicate] = useState<DuplicateQuestion | null>(null);

    const updateTask = (key: string, change: Partial<UploadTask>) =>
        setUploads((tasks) =>
            tasks.map((task) =>
                task.key === key ? { ...task, ...change } : task,
            ),
        );

    const addFiles = useCallback(
        (files: File[], replaces: number | null = null) => {
            const tasks = files.map<UploadTask>((file) => {
                const preview = URL.createObjectURL(file);
                previewsRef.current.push(preview);

                return {
                    key: newKey(),
                    file,
                    preview,
                    uploadId: null,
                    replaces,
                    status: 'waiting',
                    progress: 0,
                    message: null,
                };
            });

            setUploads((current) => [...current, ...tasks]);
        },
        [],
    );

    const joinPiece = useCallback(
        (photo: StudioPhoto, task: UploadTask) => {
            setFresh((current) => ({ ...current, [photo.id]: photo }));

            if (task.preview) {
                setPreviews((current) => ({
                    ...current,
                    [photo.id]: task.preview as string,
                }));
            }

            saver.setValues((current) => {
                if (current.photos.some((item) => item.id === photo.id)) {
                    return current;
                }

                const replacing =
                    task.replaces !== null
                        ? current.photos.findIndex(
                              (item) => item.id === task.replaces,
                          )
                        : -1;

                if (replacing >= 0) {
                    const old = current.photos[replacing];
                    const photos = [...current.photos];
                    photos[replacing] = {
                        id: photo.id,
                        label: old.label,
                        alt_text: old.alt_text,
                        replaces: old.id,
                    };

                    return { ...current, photos };
                }

                return {
                    ...current,
                    photos: [
                        ...current.photos,
                        {
                            id: photo.id,
                            label: photo.label ?? '',
                            alt_text: photo.alt_text ?? '',
                            replaces: null,
                        },
                    ],
                };
            });
        },
        [saver],
    );

    const sending = uploads.find((task) => task.status === 'sending');
    const next = uploads.find((task) => task.status === 'waiting');

    // One file at a time, in the order chosen.
    useEffect(() => {
        if (sending || !next) {
            return;
        }

        const task = next;
        const controller = new AbortController();
        controllers.current.set(task.key, controller);
        updateTask(task.key, { status: 'sending', progress: 0, message: null });

        void uploadPhoto({
            photosUrl: photosIndex.url(piece.id),
            userId,
            file: task.file,
            uploadId: task.uploadId ?? undefined,
            signal: controller.signal,
            onProgress: ({ sent, total }) =>
                updateTask(task.key, {
                    progress: total > 0 ? sent / total : 0,
                }),
        }).then((result) => {
            controllers.current.delete(task.key);

            if (result.kind === 'stored') {
                setUploads((tasks) =>
                    tasks.filter((other) => other.key !== task.key),
                );
                joinPiece(result.photo, task);

                if (!result.replayed && result.duplicates.length > 0) {
                    setDuplicate({
                        photoId: result.photo.id,
                        question:
                            result.duplicateQuestion ??
                            'This piece already has this photo. Keep both?',
                    });
                }

                return;
            }

            updateTask(task.key, {
                uploadId: result.uploadId,
                status:
                    result.kind === 'refused' || result.kind === 'not-allowed'
                        ? 'refused'
                        : result.kind === 'cancelled'
                          ? 'cancelled'
                          : 'failed',
                message: uploadMessage(result),
            });
        });
        // Starts the next file whenever the one before has finished.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sending?.key, next?.key]);

    const cancelUpload = (key: string) => {
        const controller = controllers.current.get(key);

        if (controller) {
            controller.abort();
        } else {
            updateTask(key, {
                status: 'cancelled',
                message: uploadMessage({ kind: 'cancelled' }),
            });
        }
    };

    const retryUpload = (key: string) =>
        updateTask(key, { status: 'waiting', message: null, progress: 0 });

    const dismissUpload = (key: string) =>
        setUploads((tasks) => tasks.filter((task) => task.key !== key));

    // Files chosen before the piece existed (the wizard's first step).
    useEffect(() => {
        const files = takeHandedOffFiles();

        if (files.length > 0) {
            addFiles(files);
        }
    }, [addFiles]);

    useEffect(
        () => () => {
            controllers.current.forEach((controller) => controller.abort());
            previewsRef.current.forEach((url) => URL.revokeObjectURL(url));
        },
        [],
    );

    // ---- Sizes being made: ask until they are ready --------------------

    const preparing = useMemo(() => {
        const ids = new Set<number>([
            ...values.photos.map((item) => item.id),
            ...(record.photo_details?.photos ?? []).map((photo) => photo.id),
        ]);

        return [...ids].filter((id) => {
            const photo = known.get(id);

            return (
                photo !== undefined &&
                photo.standing !== 'removed' &&
                SIZES_IN_PROGRESS.includes(photo.sizes_state)
            );
        });
    }, [values.photos, record.photo_details, known]);

    const preparingKey = preparing.join(',');

    useEffect(() => {
        if (preparingKey === '') {
            return;
        }

        let stopped = false;
        let delay = 1500;
        let timer = 0;

        const ask = async () => {
            for (const id of preparingKey.split(',').map(Number)) {
                const photo = known.get(id);

                if (!photo || stopped) {
                    continue;
                }

                try {
                    const response = await fetch(photo.status_url, {
                        headers: studioHeaders(userId),
                        credentials: 'same-origin',
                        redirect: 'manual',
                        cache: 'no-store',
                    });

                    if (response.ok) {
                        const body = (await response.json()) as {
                            photo?: StudioPhoto;
                        };

                        if (body.photo && !stopped) {
                            const answer = body.photo;
                            setFresh((current) => ({
                                ...current,
                                [answer.id]: answer,
                            }));
                        }
                    }
                } catch {
                    // Asked again on the next round.
                }
            }

            if (!stopped) {
                delay = Math.min(delay * 1.5, 8000);
                timer = window.setTimeout(() => void ask(), delay);
            }
        };

        timer = window.setTimeout(() => void ask(), delay);

        return () => {
            stopped = true;
            window.clearTimeout(timer);
        };
        // Restarted only when the set of photos being prepared changes.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [preparingKey]);

    const tryAgainSizes = async (id: number) => {
        try {
            const response = await fetch(
                tryAgain.url({ artwork: piece.id, photo: id }),
                {
                    method: 'POST',
                    headers: studioHeaders(userId),
                    credentials: 'same-origin',
                    redirect: 'manual',
                },
            );
            const body = (await response.json().catch(() => null)) as {
                photo?: StudioPhoto;
                message?: string;
            } | null;

            if (response.ok && body?.photo) {
                const answer = body.photo;
                setFresh((current) => ({ ...current, [answer.id]: answer }));
                toast.success('The photo is being prepared again.');
            } else {
                toast.error(
                    body?.message ?? 'That did not work. Please try again.',
                );
            }
        } catch {
            toast.error('The studio could not be reached. Please try again.');
        }
    };

    // ---- Arranging photographs -------------------------------------------

    const setPhotos = (change: (photos: PhotoItem[]) => PhotoItem[]) =>
        saver.setValues((current) => ({
            ...current,
            photos: change(current.photos),
        }));

    const movePhoto = (id: number, to: number) =>
        setPhotos((photos) => {
            const from = photos.findIndex((item) => item.id === id);

            if (from < 0 || to < 0 || to >= photos.length || from === to) {
                return photos;
            }

            const next = [...photos];
            const [moved] = next.splice(from, 1);
            next.splice(to, 0, moved);

            return next;
        });

    const setPhotoText = (
        id: number,
        field: 'label' | 'alt_text',
        text: string,
    ) =>
        setPhotos((photos) =>
            photos.map((item) =>
                item.id === id ? { ...item, [field]: text } : item,
            ),
        );

    /** To Removed photos. A replacement takes the one it replaced with it. */
    const removePhoto = (id: number) =>
        saver.setValues((current) => {
            const item = current.photos.find((photo) => photo.id === id);
            const removed = new Set(current.removed_photos);
            removed.add(id);

            if (item?.replaces) {
                removed.add(item.replaces);
            }

            return {
                ...current,
                photos: current.photos.filter((photo) => photo.id !== id),
                removed_photos: [...removed],
            };
        });

    const restorePhoto = (id: number) =>
        saver.setValues((current) => {
            const photo = known.get(id);

            return {
                ...current,
                removed_photos: current.removed_photos.filter(
                    (removed) => removed !== id,
                ),
                photos: current.photos.some((item) => item.id === id)
                    ? current.photos
                    : [
                          ...current.photos,
                          {
                              id,
                              label: photo?.label ?? '',
                              alt_text: photo?.alt_text ?? '',
                              replaces: null,
                          },
                      ],
            };
        });

    const listed = new Set(values.photos.map((item) => item.id));
    const markedRemoved = new Set(values.removed_photos);
    const replacedHere = new Set(
        values.photos.flatMap((item) => (item.replaces ? [item.replaces] : [])),
    );

    /** Removed photos: removed on the server, or marked here, not listed. */
    const removed: StudioPhoto[] = [];
    const seen = new Set<number>();

    for (const photo of [
        ...values.removed_photos
            .map((id) => known.get(id))
            .filter((photo): photo is StudioPhoto => photo !== undefined),
        ...(record.photo_details?.removed ?? []),
    ]) {
        if (!listed.has(photo.id) && !seen.has(photo.id)) {
            seen.add(photo.id);
            removed.push(photo);
        }
    }

    /**
     * Photos added to the piece on the site in an earlier visit and never
     * saved or discarded (she closed the window): offered, not lost.
     */
    const waiting = (record.photo_details?.photos ?? []).filter(
        (photo) =>
            photo.standing === 'staged' &&
            !listed.has(photo.id) &&
            !markedRemoved.has(photo.id),
    );

    /** Live photos that are neither listed nor removed nor being replaced. */
    const unlisted = (record.photo_details?.photos ?? []).filter(
        (photo) =>
            photo.standing === 'live' &&
            !listed.has(photo.id) &&
            !markedRemoved.has(photo.id) &&
            !replacedHere.has(photo.id),
    );

    // A photograph the server holds as part of the piece but the editor
    // does not list yet (it arrived while this screen was open, in another
    // tab): shown in the list, so it is never hidden from her.
    const unlistedKey = unlisted.map((photo) => photo.id).join(',');

    useEffect(() => {
        if (unlistedKey === '' || saver.recoveryOffer) {
            return;
        }

        const ids = unlistedKey.split(',').map(Number);
        saver.setValues((current) => ({
            ...current,
            photos: [
                ...current.photos,
                ...ids
                    .filter(
                        (id) => !current.photos.some((item) => item.id === id),
                    )
                    .map((id) => {
                        const photo = known.get(id);

                        return {
                            id,
                            label: photo?.label ?? '',
                            alt_text: photo?.alt_text ?? '',
                            replaces: null,
                        };
                    }),
            ],
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [unlistedKey]);

    // ---- Prints ----------------------------------------------------------

    const setPrints = (change: (prints: PrintRow[]) => PrintRow[]) =>
        saver.setValues((current) => ({
            ...current,
            prints: change(current.prints),
        }));

    // ---- What is missing before it can go on the site ------------------

    const busyUploads = uploads.filter(
        (task) => task.status === 'waiting' || task.status === 'sending',
    ).length;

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

    if (values.availability === 'available' && values.price.trim() === '') {
        missing.push({
            key: 'price',
            text: 'Give a price, because the piece is marked Available.',
            field: 'price',
            targetId: FIELD_IDS.price,
        });
    }

    // ---- Explicit actions ------------------------------------------------

    const [message, setMessage] = useState<string | null>(null);
    const [working, setWorking] = useState(false);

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
            "The piece can't go on the site yet.",
        );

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

    /** A piece on the site: back to what is on the site, here and there. */
    const discardChanges = async () => {
        const discarded = saver.discard();
        setMessage(null);
        setUploads((tasks) =>
            tasks.filter(
                (task) =>
                    task.status === 'sending' || task.status === 'waiting',
            ),
        );
        const result = await saver.action(discard.url(piece.id));

        if (!result.ok) {
            setMessage(
                refusal(
                    result,
                    'Your changes were put back here, but photos you added may still be waiting.',
                ),
            );

            return;
        }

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

        router.delete(moveToTrash.url(piece.id), {
            headers: sent.headers,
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
        cancelUpload,
        retryUpload,
        dismissUpload,
        tryAgainSizes,
        duplicate,
        answerDuplicate: (keepBoth: boolean) => {
            if (duplicate && !keepBoth) {
                removePhoto(duplicate.photoId);
            }

            setDuplicate(null);
        },
        movePhoto,
        setPhotoText,
        removePhoto,
        restorePhoto,
        removed,
        waiting,
        setPrints,
        missing,
        message,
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
