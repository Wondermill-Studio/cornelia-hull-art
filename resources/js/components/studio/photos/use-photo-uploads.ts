import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import type { StudioPhoto, UploadResult } from '@/lib/photos/upload';
import { uploadPhoto } from '@/lib/photos/upload';
import { USER_HEADER, xsrfToken } from '@/lib/saving/transport';

/** What the studio calls a photograph here: a piece's photo, a page's picture. */
export type PhotoNoun = 'photo' | 'picture';

/** One file on its way to the piece or page. */
export type UploadTask<C = null> = {
    key: string;
    file: File;
    /** The browser's own picture of the file, shown at once. */
    preview: string | null;
    /** Kept across retries, so the server never stores it twice. */
    uploadId: string | null;
    /** For Replace: the photograph this one takes the place of. */
    replaces: number | null;
    /** What the editor that asked for it needs once it has arrived. */
    context: C;
    status: 'waiting' | 'sending' | 'refused' | 'failed' | 'cancelled';
    /** 0 to 1. */
    progress: number;
    /** In her words; for a refusal, the server's. */
    message: string | null;
};

/** The buttons of an upload: Stop sending, Try again, Forget it. */
export type UploadControls = {
    cancelUpload: (key: string) => void;
    retryUpload: (key: string) => void;
    dismissUpload: (key: string) => void;
};

export type StoredUpload = Extract<UploadResult, { kind: 'stored' }>;

const SIZES_IN_PROGRESS = ['pending', 'regenerating'];

function rank(photo: StudioPhoto): number {
    return SIZES_IN_PROGRESS.includes(photo.sizes_state) ? 0 : 1;
}

function newKey(): string {
    return Math.random().toString(36).slice(2) + Date.now().toString(36);
}

/** Headers for the studio's own JSON requests (the photo routes). */
export function studioHeaders(userId: number): Record<string, string> {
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

export function uploadMessage(result: UploadResult, noun: PhotoNoun): string {
    switch (result.kind) {
        case 'refused':
        case 'not-allowed':
            return (
                result.message ||
                `The studio did not take this ${noun}. Try another copy of it.`
            );
        case 'signed-out':
            return `You were signed out, so this ${noun} was not added. Sign in again, then press Try again.`;
        case 'other-user':
            return `Someone else is signed in on this computer now, so this ${noun} was not added.`;
        case 'cancelled':
            return `You stopped sending this ${noun}.`;
        case 'mismatch':
            return `This ${noun} did not arrive as it was sent. Press Try again.`;
        case 'failed':
            return `This ${noun} has not arrived yet: the studio could not be reached. Press Try again.`;
        default:
            return '';
    }
}

export type PhotoUploadsOptions<C> = {
    /** The piece's or page's photo routes, e.g. /studio/pages/3/photos */
    photosUrl: string;
    userId: number;
    noun: PhotoNoun;
    /** The photographs as the stored record presents them (PhotoPresenter::all). */
    details: { photos: StudioPhoto[]; removed: StudioPhoto[] } | undefined;
    /** Photographs whose sizes are asked after while they are being made. */
    watching: number[];
    /** "Try again" after sizes could not be made. */
    tryAgainUrl: (photoId: number) => string;
    /** A file has arrived and the server confirmed it (positive confirmation). */
    onStored: (
        photo: StudioPhoto,
        task: UploadTask<C>,
        result: StoredUpload,
    ) => void;
};

/**
 * The photographs of one piece or page as an editor works with them (plan
 * section 6, "Uploads"; D-126), shared by the artwork editor and the page
 * editor: files sent one at a time through lib/photos/upload.ts, each with
 * its progress, Stop sending, Try again and the server's own words for a
 * refusal; what the server says about each photograph, merged with fresher
 * answers; and the sizes being made, asked after until they are ready.
 *
 * Where a photograph goes once it has arrived is the editor's: onStored.
 */
export function usePhotoUploads<C = null>(options: PhotoUploadsOptions<C>) {
    const { photosUrl, userId, noun, details, watching, tryAgainUrl } = options;
    const onStoredRef = useRef(options.onStored);

    useEffect(() => {
        onStoredRef.current = options.onStored;
    });

    // ---- What the server says about each photograph -------------------

    const [fresh, setFresh] = useState<Record<number, StudioPhoto>>({});
    const [previews, setPreviews] = useState<Record<number, string>>({});
    const previewsRef = useRef<string[]>([]);

    const known = useMemo(() => {
        const map = new Map<number, StudioPhoto>();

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
    }, [details, fresh]);

    const detailOf = useCallback(
        (id: number): StudioPhoto | null => known.get(id) ?? null,
        [known],
    );

    // ---- Uploads ---------------------------------------------------------

    const [uploads, setUploads] = useState<UploadTask<C>[]>([]);
    const controllers = useRef(new Map<string, AbortController>());

    const updateTask = (key: string, change: Partial<UploadTask<C>>) =>
        setUploads((tasks) =>
            tasks.map((task) =>
                task.key === key ? { ...task, ...change } : task,
            ),
        );

    /** Starts sending files, in order. Returns each one's key. */
    const addFiles = useCallback(
        (
            files: File[],
            replaces: number | null = null,
            context: C = null as C,
        ): string[] => {
            const tasks = files.map<UploadTask<C>>((file) => {
                const preview = URL.createObjectURL(file);
                previewsRef.current.push(preview);

                return {
                    key: newKey(),
                    file,
                    preview,
                    uploadId: null,
                    replaces,
                    context,
                    status: 'waiting',
                    progress: 0,
                    message: null,
                };
            });

            setUploads((current) => [...current, ...tasks]);

            return tasks.map((task) => task.key);
        },
        [],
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
            photosUrl,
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
                setFresh((current) => ({
                    ...current,
                    [result.photo.id]: result.photo,
                }));

                if (task.preview) {
                    setPreviews((current) => ({
                        ...current,
                        [result.photo.id]: task.preview as string,
                    }));
                }

                onStoredRef.current(result.photo, task, result);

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
                message: uploadMessage(result, noun),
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
                message: uploadMessage({ kind: 'cancelled' }, noun),
            });
        }
    };

    const retryUpload = (key: string) =>
        updateTask(key, { status: 'waiting', message: null, progress: 0 });

    const dismissUpload = (key: string) =>
        setUploads((tasks) => tasks.filter((task) => task.key !== key));

    /** Forgets every upload that is not on its way (Discard changes). */
    const forgetFinishedUploads = () =>
        setUploads((tasks) =>
            tasks.filter(
                (task) =>
                    task.status === 'sending' || task.status === 'waiting',
            ),
        );

    useEffect(
        () => () => {
            controllers.current.forEach((controller) => controller.abort());
            previewsRef.current.forEach((url) => URL.revokeObjectURL(url));
        },
        [],
    );

    const busyUploads = uploads.filter(
        (task) => task.status === 'waiting' || task.status === 'sending',
    ).length;

    // ---- Sizes being made: ask until they are ready --------------------

    const preparing = useMemo(() => {
        const ids = new Set<number>([
            ...watching,
            ...(details?.photos ?? []).map((photo) => photo.id),
        ]);

        return [...ids].filter((id) => {
            const photo = known.get(id);

            return (
                photo !== undefined &&
                photo.standing !== 'removed' &&
                SIZES_IN_PROGRESS.includes(photo.sizes_state)
            );
        });
    }, [watching, details, known]);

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
            const response = await fetch(tryAgainUrl(id), {
                method: 'POST',
                headers: studioHeaders(userId),
                credentials: 'same-origin',
                redirect: 'manual',
            });
            const body = (await response.json().catch(() => null)) as {
                photo?: StudioPhoto;
                message?: string;
            } | null;

            if (response.ok && body?.photo) {
                const answer = body.photo;
                setFresh((current) => ({ ...current, [answer.id]: answer }));
                toast.success(`The ${noun} is being prepared again.`);
            } else {
                toast.error(
                    body?.message ?? 'That did not work. Please try again.',
                );
            }
        } catch {
            toast.error('The studio could not be reached. Please try again.');
        }
    };

    const controls: UploadControls = {
        cancelUpload,
        retryUpload,
        dismissUpload,
    };

    return {
        known,
        detailOf,
        previews,
        uploads,
        busyUploads,
        addFiles,
        controls,
        cancelUpload,
        retryUpload,
        dismissUpload,
        forgetFinishedUploads,
        tryAgainSizes,
    };
}

export type PhotoUploads<C = null> = ReturnType<typeof usePhotoUploads<C>>;
