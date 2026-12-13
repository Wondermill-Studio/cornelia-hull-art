import { useEffect, useState } from 'react';
import type { RefObject } from 'react';
import { usePhotoUploads } from '@/components/studio/photos/use-photo-uploads';
import type { UploadTask } from '@/components/studio/photos/use-photo-uploads';
import type { StudioPhoto } from '@/lib/photos/upload';
import type { PhotoDetails, PhotoItem } from './types';

export type DuplicateQuestion = { photoId: number; question: string };

/** The part of a record's values that lists its photographs. */
export type ListedPhotoValues = {
    photos: PhotoItem[];
    removed_photos: number[];
};

/**
 * The photographs of a record whose editor lists them in order (a piece,
 * a made-to-order series): sending files, joining the list when each has
 * arrived, arranging, describing, removing and restoring them, and what
 * the server holds that the list does not show yet. One copy, for
 * useArtworkEditor and useSeriesEditor, as App\Saving\Concerns\SavesListedPhotos
 * is on the server.
 *
 * Photographs are sent one file at a time, outside the save queue
 * (lib/photos/upload.ts), and join the record's list when the server has
 * confirmed each one. Their sizes are asked after until they are ready.
 */
export function useListedPhotos<V extends ListedPhotoValues>({
    saver,
    details,
    userId,
    photosUrl,
    tryAgainUrl,
    duplicateQuestion,
    sending,
    blank,
}: {
    saver: {
        values: V;
        setValues: (change: V | ((current: V) => V)) => void;
        recoveryOffer: unknown;
    };
    /** What the server says about each photograph (the record's `photo_details`). */
    details: PhotoDetails | undefined;
    userId: number;
    photosUrl: string;
    tryAgainUrl: (id: number) => string;
    /** Asked when a file is one the record already has. */
    duplicateQuestion: string;
    /** Kept at the number of files on their way: leaving is not settled while there are any. */
    sending: RefObject<number>;
    /** What a photograph joining the list starts with besides its words (a piece's: no side). */
    blank?: Partial<PhotoItem>;
}) {
    const { values } = saver;
    const record = { photo_details: details };

    const [duplicate, setDuplicate] = useState<DuplicateQuestion | null>(null);

    /** A photograph that arrived joins the list, or takes the place it replaces. */
    const joinPiece = (photo: StudioPhoto, task: UploadTask) => {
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
                // Its words, and its side if it has one, pass to the new photo.
                photos[replacing] = { ...old, id: photo.id, replaces: old.id };

                return { ...current, photos };
            }

            return {
                ...current,
                photos: [
                    ...current.photos,
                    {
                        ...blank,
                        id: photo.id,
                        label: photo.label ?? '',
                        caption: photo.caption ?? '',
                        alt_text: photo.alt_text ?? '',
                        replaces: null,
                    },
                ],
            };
        });
    };

    const photos = usePhotoUploads<null>({
        photosUrl,
        userId,
        noun: 'photo',
        details: record.photo_details,
        watching: values.photos.map((item) => item.id),
        tryAgainUrl,
        onStored: (photo, task, result) => {
            joinPiece(photo, task);

            if (!result.replayed && result.duplicates.length > 0) {
                setDuplicate({
                    photoId: photo.id,
                    question: result.duplicateQuestion ?? duplicateQuestion,
                });
            }
        },
    });

    const { known, busyUploads } = photos;

    useEffect(() => {
        sending.current = busyUploads;
    }, [busyUploads, sending]);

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
        field: 'label' | 'caption' | 'alt_text',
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
                              ...blank,
                              id,
                              label: photo?.label ?? '',
                              caption: photo?.caption ?? '',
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
                            ...blank,
                            id,
                            label: photo?.label ?? '',
                            caption: photo?.caption ?? '',
                            alt_text: photo?.alt_text ?? '',
                            replaces: null,
                        };
                    }),
            ],
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [unlistedKey]);

    return {
        photos,
        known,
        busyUploads,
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
    };
}
