import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { useListedPhotos } from '@/components/studio/artwork/use-listed-photos';
import { showUndoMessage } from '@/components/studio/undo-message';
import { useClearWhenResolved } from '@/hooks/use-clear-when-resolved';
import { useRecordSaver } from '@/hooks/use-record-saver';
import { cents, priceProblem } from '@/lib/price';
import { discardRefusal } from '@/lib/saving/discard-refusal';
import type { ActionResult } from '@/lib/saving/save-queue';
import type { RecordState } from '@/lib/saving/transport';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import {
    archive,
    discard,
    moveToTrash,
    publish,
    restore,
    save,
    unpublish,
} from '@/routes/studio/series';
import { index as photosIndex, tryAgain } from '@/routes/studio/series/photos';
import { adjustmentCents, SERIES_FIELD_IDS } from './types';
import type {
    SeriesMissing,
    SeriesProps,
    SeriesRecord,
    SeriesValues,
    StyleRow,
} from './types';

/**
 * New styles get the numbers the server gave them as soon as a save is
 * stored, so they are never matched by their name again.
 */
function numberNewStyles(
    sent: SeriesValues,
    stored: RecordState<SeriesValues>,
): ((values: SeriesValues) => SeriesValues) | null {
    const storedRows = stored.values.styles;
    const numbers = new Map<string, number>();

    if (storedRows.length !== sent.styles.length) {
        return null;
    }

    sent.styles.forEach((row, at) => {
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
        styles: values.styles.map((row) =>
            row.id === null && row.key && numbers.has(row.key)
                ? { ...row, id: numbers.get(row.key) ?? null }
                : row,
        ),
    });
}

/** A replacement that a save has carried out is an ordinary photo from then on. */
function settleReplacements(
    sent: SeriesValues,
    stored: RecordState<SeriesValues>,
): ((values: SeriesValues) => SeriesValues) | null {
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

function learnFromSave(
    sent: SeriesValues,
    stored: RecordState<SeriesValues>,
): ((values: SeriesValues) => SeriesValues) | null {
    const changes = [
        numberNewStyles(sent, stored),
        settleReplacements(sent, stored),
    ].filter((change) => change !== null);

    return changes.length === 0
        ? null
        : (values) => changes.reduce((next, change) => change(next), values);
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
            return 'This series was changed somewhere else.';
        case 'unsaved':
            return 'Your latest changes are not saved yet, so nothing else was done.';
        default:
            return fallback;
    }
}

const NOT_A_PRICE = 'The price must be a number, such as 85.';

/**
 * The state and the actions of one made-to-order series' editor: the
 * same save queue (useRecordSaver) and the same photograph parts
 * (useListedPhotos) as a piece's. A draft saves itself; a series on the
 * site waits for Save changes.
 */
export function useSeriesEditor(series: SeriesProps) {
    const { auth } = usePage().props;
    const userId = auth.user.id;
    const sendingPhotos = useRef(0);
    const saver = useRecordSaver<SeriesValues>({
        record: { type: 'series', id: series.id },
        noun: 'series',
        initial: series,
        saveUrl: save.url(series.id),
        modeFor: (record) =>
            record.status === 'published' ? 'manual' : 'auto',
        discardUrl: discard.url(series.id),
        uploads: { count: sendingPhotos, noun: 'photo' },
        afterSaved: learnFromSave,
    });

    const record = saver.record as SeriesRecord;
    const { values } = saver;
    const status = record.status;
    const onSite = status === 'published';

    const listed = useListedPhotos<SeriesValues>({
        saver,
        details: record.photo_details,
        userId,
        photosUrl: photosIndex.url(series.id),
        tryAgainUrl: (id) => tryAgain.url({ series: series.id, photo: id }),
        duplicateQuestion: 'This series already has this photo. Keep both?',
        sending: sendingPhotos,
    });
    const { photos, known, busyUploads } = listed;

    // ---- Styles ------------------------------------------------------------

    const setStyles = (change: (styles: StyleRow[]) => StyleRow[]) =>
        saver.setValues((current) => ({
            ...current,
            styles: change(current.styles),
        }));

    /** Ticks or unticks one photograph for one style (by its place in the list). */
    const toggleStylePhoto = (styleAt: number, photoId: number) =>
        setStyles((styles) =>
            styles.map((style, at) =>
                at !== styleAt
                    ? style
                    : {
                          ...style,
                          photos: style.photos.includes(photoId)
                              ? style.photos.filter((id) => id !== photoId)
                              : [...style.photos, photoId].sort(
                                    (a, b) => a - b,
                                ),
                      },
            ),
        );

    // ---- What is missing before it can go on the site ---------------------

    const missing: SeriesMissing[] = [];

    if (busyUploads > 0) {
        missing.push({
            key: 'uploads',
            text:
                busyUploads === 1
                    ? 'A photo is still being sent. Wait until it has arrived.'
                    : `${busyUploads} photos are still being sent. Wait until they have arrived.`,
            targetId: SERIES_FIELD_IDS.photos,
        });
    }

    if (values.title.trim() === '') {
        missing.push({
            key: 'title',
            text: 'Give the series a title.',
            targetId: SERIES_FIELD_IDS.title,
        });
    }

    if (values.photos.length === 0) {
        missing.push({
            key: 'photos',
            text: 'Add at least one photo of the series.',
            targetId: SERIES_FIELD_IDS.photos,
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
            targetId: SERIES_FIELD_IDS.photos,
        });
    }

    values.photos.forEach((item, index) => {
        if (item.alt_text.trim() === '') {
            missing.push({
                key: `alt-${item.id}`,
                text: `Describe photo ${index + 1} for people who cannot see it.`,
                targetId: `photo-${item.id}-alt`,
            });
        }
    });

    // As the server checks it.
    if (values.order_mode === 'direct') {
        const text =
            values.price.trim() === ''
                ? 'Give a price, because a piece from this series is bought directly.'
                : (priceProblem(values.price, NOT_A_PRICE) ??
                  (cents(values.price) === 0
                      ? 'Give a price above 0, because a piece from this series is bought directly.'
                      : (saver.errors.price ?? null)));

        if (text !== null) {
            missing.push({
                key: 'price',
                text,
                targetId: SERIES_FIELD_IDS.price,
            });
        } else {
            const base = cents(values.price) ?? 0;

            values.styles.forEach((style, at) => {
                const adds = adjustmentCents(style.price);

                if (adds !== null && base + adds < 1) {
                    missing.push({
                        key: `style-price-${at}`,
                        text: `“${style.label}” would cost 0 or less. Take off less than the series’ price.`,
                        targetId: `style-${at}-price`,
                    });
                }
            });
        }
    }

    // ---- Explicit actions --------------------------------------------------

    // As in a piece's editor: a refused "Put on the site" is told apart,
    // and answered in the "Before it can go on the site" box.
    const [message, setMessageText] = useState<string | null>(null);
    const [publishRefused, setPublishRefused] = useState(false);
    const setMessage = (next: string | null) => {
        setPublishRefused(false);
        setMessageText(next);
    };

    useClearWhenResolved(
        message,
        Object.keys(saver.errors).length +
            (publishRefused ? missing.length : 0),
        () => setMessage(null),
    );
    const [working, setWorking] = useState(false);

    useEffect(() => {
        sendingPhotos.current = busyUploads;
    }, [busyUploads]);

    const title = (record.values.title || '').trim() || 'Untitled series';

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

    const putOnSite = async () => {
        const ok = await run(
            publish.url(series.id),
            'The series can’t go on the site yet.',
        );
        setPublishRefused(!ok);

        if (ok) {
            const name =
                (saver.record.values.title || '').trim() || 'The series';
            showUndoMessage({
                message: `“${name}” is on the site now.`,
                undoLabel: 'Take it off again',
                onUndo: () =>
                    void run(
                        unpublish.url(series.id),
                        'The series is still on the site.',
                    ),
            });
        }

        return ok;
    };

    const takeOffSite = async () => {
        if (
            await run(
                unpublish.url(series.id),
                'The series is still on the site.',
            )
        ) {
            showUndoMessage({
                message:
                    'The series was taken off the site. It is a draft again.',
                undoLabel: 'Put it back',
                onUndo: () => void putOnSite(),
            });
        }
    };

    const hide = async () => {
        if (
            await run(
                archive.url(series.id),
                'The series is still on the site.',
            )
        ) {
            showUndoMessage({
                message:
                    'The series is hidden. It is kept here, but not on the site.',
                undoLabel: 'Put it back',
                onUndo: () => void putOnSite(),
            });
        }
    };

    const discardChanges = async () => {
        // Her changes leave the editor first, so asking the server cannot
        // save them on the way (an action saves what is waiting).
        const discarded = saver.discard();
        setMessage(null);
        const result = await saver.action(discard.url(series.id));

        if (!result.ok) {
            saver.setValues(discarded);
            setMessage(discardRefusal(result, 'series'));

            return;
        }

        photos.forgetFinishedUploads();

        showUndoMessage({
            message:
                'Your changes were discarded. The series on the site is as it was.',
            undoLabel: 'Bring them back',
            onUndo: () => saver.setValues(discarded),
        });
    };

    const trash = async () => {
        setMessage(null);

        if (!(await saver.flush())) {
            setMessage(
                'Your latest changes are not saved yet, so the series was not moved to the trash.',
            );

            return;
        }

        const sent = submission();

        // Settles when the server has answered, so the dialog that asked
        // can wait with it (ConfirmDialog).
        await new Promise<void>((answered) => {
            router.delete(moveToTrash.url(series.id), {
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
                                restore.url(series.id),
                                {},
                                {
                                    headers: back.headers,
                                    preserveScroll: true,
                                    onSuccess: () => {
                                        if (back.confirmed()) {
                                            toast.success(
                                                `“${title}” is back with your series.`,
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

    return {
        saver,
        series,
        record,
        values,
        status,
        onSite,
        title,
        detailOf: photos.detailOf,
        previews: photos.previews,
        uploads: photos.uploads,
        addFiles: photos.addFiles,
        uploadControls: photos.controls,
        tryAgainSizes: photos.tryAgainSizes,
        duplicate: listed.duplicate,
        answerDuplicate: listed.answerDuplicate,
        movePhoto: listed.movePhoto,
        setPhotoText: listed.setPhotoText,
        removePhoto: listed.removePhoto,
        restorePhoto: listed.restorePhoto,
        removed: listed.removed,
        waiting: listed.waiting,
        setStyles,
        toggleStylePhoto,
        missing,
        message,
        publishRefusal: publishRefused ? message : null,
        setMessage,
        working,
        putOnSite,
        takeOffSite,
        hide,
        discardChanges,
        trash,
    };
}

export type SeriesEditor = ReturnType<typeof useSeriesEditor>;
