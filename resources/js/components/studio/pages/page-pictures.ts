import { useRef, useState } from 'react';
import type {
    RichTextPictures,
    RichTextPictureView,
} from '@/components/rich-text/types';
import { usePhotoUploads } from '@/components/studio/photos/use-photo-uploads';
import type { RecordSaver } from '@/hooks/use-record-saver';
import type { StudioPhoto } from '@/lib/photos/upload';
import { index as photosIndex, tryAgain } from '@/routes/studio/pages/photos';

/** One picture the main text places, as the save sends it (App\Saving\PageForm). */
export type PagePicture = { id: number; alt_text: string };

export type PageValues = {
    title: string;
    intro: string;
    /** Rich text (HTML); pictures as `<figure data-photo="12"></figure>`. */
    body: string;
    meta_description: string;
    /** The pictures the text places, in its order, each with what it shows. */
    pictures: PagePicture[];
    /** Pictures taken out of the text here, removed when the text is saved. */
    removed_pictures: number[];
};

export type PageDetails = {
    photo_details?: { photos: StudioPhoto[]; removed: StudioPhoto[] };
};

/** Where a picture goes once it has arrived, and what she said it shows. */
type Arrival = { place: (photo: number) => void; alt: string };

/**
 * The stored form of a placed picture: exactly what the editor writes and
 * the server keeps (App\Support\PictureNodes), so it can be found in the
 * text as it is.
 */
const FIGURE = /<figure data-photo="([1-9][0-9]{0,9})"><\/figure>/g;

export function figure(id: number): string {
    return `<figure data-photo="${id}"></figure>`;
}

/** The photographs the text places, each once, in order. */
export function placedIn(body: string): number[] {
    const ids: number[] = [];

    for (const match of body.matchAll(FIGURE)) {
        const id = Number(match[1]);

        if (!ids.includes(id)) {
            ids.push(id);
        }
    }

    return ids;
}

/**
 * The values once the text is `body`: the pictures it places, each keeping
 * what she said it shows, and the ones it no longer places marked to be
 * removed when it is saved (placed again, they are not).
 */
export function withBody(
    current: PageValues,
    body: string,
    altOf: (id: number) => string,
): PageValues {
    const before = placedIn(current.body);
    const after = placedIn(body);
    const alts = new Map(
        current.pictures.map((picture) => [picture.id, picture.alt_text]),
    );
    const removed = new Set(current.removed_pictures);

    before.filter((id) => !after.includes(id)).forEach((id) => removed.add(id));
    after.forEach((id) => removed.delete(id));

    return {
        ...current,
        body,
        pictures: after.map((id) => ({
            id,
            alt_text: alts.get(id) ?? altOf(id),
        })),
        removed_pictures: [...removed],
    };
}

/**
 * The page editor's pictures (work package 9): sent with the shared upload
 * client, placed in the main text by number, described in the list below
 * it. Whether they are on the site follows the page and its Save
 * (App\Saving\PageForm): on a draft each arrives live and saves itself with
 * the text; on a page on the site each waits, private, until Save changes,
 * and Discard changes removes it again.
 */
export function usePagePictures({
    saver,
    pageId,
    userId,
}: {
    saver: RecordSaver<PageValues>;
    pageId: number;
    userId: number;
}) {
    const { values } = saver;
    const record = saver.record as typeof saver.record & PageDetails;
    const details = record.photo_details;
    // What she typed for each picture, kept while it is out of the text.
    const typed = useRef(new Map<number, string>());
    const [adding, setAdding] = useState<{
        place: (photo: number) => void;
    } | null>(null);

    const uploads = usePhotoUploads<Arrival | null>({
        photosUrl: photosIndex.url(pageId),
        userId,
        noun: 'picture',
        details,
        watching: values.pictures.map((picture) => picture.id),
        tryAgainUrl: (id) => tryAgain.url({ page: pageId, photo: id }),
        onStored: (photo, task) => {
            const arrival = task.context;

            if (arrival?.alt) {
                typed.current.set(photo.id, arrival.alt);
            }

            if (task.replaces !== null) {
                replaceIn(task.replaces, photo.id);
            } else if (!placedIn(saver.values.body).includes(photo.id)) {
                arrival?.place(photo.id);
            }
        },
    });

    const { known, previews } = uploads;

    const altOf = (id: number) =>
        typed.current.get(id) ?? known.get(id)?.alt_text ?? '';

    const setBody = (body: string) =>
        saver.setValues((current) => withBody(current, body, altOf));

    /** Swaps one picture for another where it stands in the text. */
    const replaceIn = (old: number, replacement: number) =>
        saver.setValues((current) => {
            const alt =
                current.pictures.find((picture) => picture.id === old)
                    ?.alt_text ?? '';

            if (alt) {
                typed.current.set(replacement, alt);
            }

            return withBody(
                current,
                current.body.split(figure(old)).join(figure(replacement)),
                altOf,
            );
        });

    const setAlt = (id: number, text: string) => {
        typed.current.set(id, text);
        saver.setValues((current) => ({
            ...current,
            pictures: current.pictures.map((picture) =>
                picture.id === id ? { ...picture, alt_text: text } : picture,
            ),
        }));
    };

    /** Out of the text, to Removed pictures (removed when the text is saved). */
    const takeOut = (id: number) =>
        saver.setValues((current) =>
            withBody(current, current.body.split(figure(id)).join(''), altOf),
        );

    /** Back into the text, at its end. */
    const putBack = (id: number) =>
        saver.setValues((current) =>
            placedIn(current.body).includes(id)
                ? current
                : withBody(current, current.body + figure(id), altOf),
        );

    const placed = new Set(values.pictures.map((picture) => picture.id));

    /** Removed: removed on the server or taken out here, and not in the text. */
    const removed: StudioPhoto[] = [];
    const seen = new Set<number>();

    for (const photo of [
        ...values.removed_pictures
            .map((id) => known.get(id))
            .filter((photo): photo is StudioPhoto => photo !== undefined),
        ...(details?.removed ?? []),
    ]) {
        if (!placed.has(photo.id) && !seen.has(photo.id)) {
            seen.add(photo.id);
            removed.push(photo);
        }
    }

    const markedRemoved = new Set(values.removed_pictures);

    /**
     * Pictures of the page that the text does not place and nothing has
     * removed: one that arrived after she left, or in another tab. Offered,
     * never hidden.
     */
    const unplaced = (details?.photos ?? []).filter(
        (photo) => !placed.has(photo.id) && !markedRemoved.has(photo.id),
    );

    const view = (id: number): RichTextPictureView | null => {
        const photo = known.get(id);

        if (!photo) {
            return null;
        }

        const index = values.pictures.findIndex((picture) => picture.id === id);
        const size = photo.sizes.gallery ?? photo.sizes.thumbnail;
        const alt = values.pictures[index]?.alt_text ?? photo.alt_text ?? '';

        return {
            src: size?.url ?? previews[id] ?? null,
            width: size?.width ?? photo.width,
            height: size?.height ?? photo.height,
            alt,
            name: `Picture ${index >= 0 ? index + 1 : ''}`.trim(),
            note:
                photo.sizes_state === 'failed'
                    ? 'could not be prepared; see below the text'
                    : photo.sizes_state === 'pending'
                      ? 'preparing…'
                      : alt.trim() === ''
                        ? 'not described yet'
                        : null,
        };
    };

    const editorPictures: RichTextPictures = {
        view,
        onAdd: (place) => setAdding({ place }),
    };

    /** Sends a file; once it has arrived, it is placed where she asked. */
    const send = (file: File, alt: string) => {
        if (!adding) {
            return;
        }

        uploads.addFiles([file], null, {
            place: adding.place,
            alt: alt.trim(),
        });
        setAdding(null);
    };

    const replace = (id: number, file: File) =>
        uploads.addFiles([file], id, null);

    return {
        uploads,
        known,
        previews,
        editorPictures,
        adding,
        openAdding: () =>
            setAdding({
                // From the list below the text: at its end.
                place: (photo) => putBack(photo),
            }),
        closeAdding: () => setAdding(null),
        send,
        replace,
        setBody,
        setAlt,
        takeOut,
        putBack,
        removed,
        unplaced,
    };
}

export type PagePictures = ReturnType<typeof usePagePictures>;
