import { ImagePlus, Replace, Trash2 } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { EditorDialogForm } from '@/components/rich-text/editor-dialog';
import { Field } from '@/components/studio';
import {
    PHOTO_ACCEPT,
    Picture,
    RemovedPhotos,
    SizesState,
    TEXTAREA_CLASS,
    TOUCH,
    UploadProgress,
    UploadTile,
} from '@/components/studio/photos/photo-parts';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent } from '@/components/ui/dialog';
import type { RecordSaver } from '@/hooks/use-record-saver';
import { cn } from '@/lib/utils';
import type { PagePicture, PagePictures, PageValues } from './page-pictures';

const ALT_HINT =
    'For people who cannot see it, and for search engines. Needed before the page goes on the site.';

/**
 * "Add a picture": the file, and what it shows. The picture goes into the
 * main text where the cursor was once it has arrived; until then its
 * progress shows under the text, with Stop sending and Try again.
 */
export function AddPictureDialog({
    pictures,
    altMax,
}: {
    pictures: PagePictures;
    altMax: number;
}) {
    return (
        <Dialog
            open={pictures.adding !== null}
            onOpenChange={(next) => !next && pictures.closeAdding()}
        >
            <DialogContent>
                {/* Mounted only while open, so it starts fresh each time. */}
                {pictures.adding !== null && (
                    <AddPictureForm pictures={pictures} altMax={altMax} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function AddPictureForm({
    pictures,
    altMax,
}: {
    pictures: PagePictures;
    altMax: number;
}) {
    const [file, setFile] = useState<File | null>(null);
    const [alt, setAlt] = useState('');
    const [problem, setProblem] = useState<string | null>(null);
    const fileId = useId();
    const altId = useId();

    const submit = () => {
        if (!file) {
            setProblem('Choose the picture to add.');
            document.getElementById(fileId)?.focus();

            return;
        }

        pictures.send(file, alt);
    };

    return (
        <EditorDialogForm
            title="Add a picture"
            description="It goes into the main text where your cursor is, whole, at its own shape."
            onSubmit={submit}
            onCancel={pictures.closeAdding}
            submitLabel="Add the picture"
        >
            <div className="grid gap-2">
                <label htmlFor={fileId} className="text-base font-semibold">
                    The picture
                </label>
                <input
                    id={fileId}
                    type="file"
                    accept={PHOTO_ACCEPT}
                    aria-invalid={problem ? true : undefined}
                    aria-describedby={problem ? `${fileId}-problem` : undefined}
                    className="min-h-11 text-base file:mr-3 file:min-h-11 file:rounded-md file:border file:border-input file:bg-background file:px-4 file:text-base file:font-medium"
                    onChange={(event) => {
                        setFile(event.target.files?.[0] ?? null);
                        setProblem(null);
                    }}
                />
                {problem && (
                    <p
                        id={`${fileId}-problem`}
                        className="text-base font-medium text-destructive-foreground"
                    >
                        {problem}
                    </p>
                )}
            </div>
            <div className="grid gap-2">
                <label htmlFor={altId} className="text-base font-semibold">
                    What the picture shows
                </label>
                <p
                    id={`${altId}-hint`}
                    className="text-base text-muted-foreground"
                >
                    {ALT_HINT} You can also say it later.
                </p>
                <textarea
                    id={altId}
                    rows={2}
                    value={alt}
                    maxLength={altMax}
                    aria-describedby={`${altId}-hint`}
                    className={TEXTAREA_CLASS}
                    onChange={(event) => setAlt(event.target.value)}
                />
            </div>
        </EditorDialogForm>
    );
}

/**
 * Under the main text: each picture it places, whole, with what it shows,
 * Replace and Remove; the files on their way; pictures the text does not
 * place; and the removed ones, each with Put back.
 */
export function PicturesField({
    saver,
    pictures,
    onSite,
    altMax,
}: {
    saver: RecordSaver<PageValues>;
    pictures: PagePictures;
    onSite: boolean;
    altMax: number;
}) {
    const { values, errors } = saver;
    const error = errors.pictures ?? errors.removed_pictures;
    const arriving = pictures.uploads.uploads.filter(
        (task) => task.replaces === null,
    );
    const addButton = useRef<HTMLButtonElement>(null);
    const [announcement, setAnnouncement] = useState('');

    /** After the list has changed: the focus to an element, or Add a picture. */
    const focusLater = (id: string | null) =>
        window.requestAnimationFrame(() => {
            const target = id ? document.getElementById(id) : null;
            (target ?? addButton.current)?.focus();
        });

    /**
     * Out of the text, to Removed pictures. The focus goes to the picture
     * that takes its place in the list (or the one before, or Add a
     * picture), and it is said.
     */
    const takeOut = (picture: PagePicture, index: number) => {
        const rest = values.pictures.filter((other) => other.id !== picture.id);
        const next = rest[Math.min(index, rest.length - 1)];
        pictures.takeOut(picture.id);
        setAnnouncement(
            `Picture ${index + 1} removed from the text. It is under Removed pictures, where Put back returns it.`,
        );
        focusLater(next ? `picture-${next.id}-remove` : null);
    };

    /** Back at the end of the text; the focus goes to it, and it is said. */
    const putBack = (id: number) => {
        pictures.putBack(id);
        setAnnouncement(
            `Picture put back at the end of the text. It is picture ${values.pictures.length + 1}.`,
        );
        focusLater(`picture-${id}-heading`);
    };

    return (
        <section
            aria-labelledby="page-pictures"
            data-slot="page-pictures"
            className="grid gap-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h3 id="page-pictures" className="text-lg font-semibold">
                    Pictures in the main text
                </h3>
                <Button
                    ref={addButton}
                    type="button"
                    variant="outline"
                    className={TOUCH}
                    onClick={pictures.openAdding}
                >
                    <ImagePlus aria-hidden="true" />
                    Add a picture
                </Button>
            </div>
            <p className="text-base text-muted-foreground">
                {values.pictures.length === 0
                    ? 'None yet. Put your cursor where a picture should go, then press Picture above the text.'
                    : 'Drag a picture in the text to move it. Each one shows whole, never cut.'}
                {onSite &&
                    ' New pictures are not on the site until you press Save changes.'}
            </p>

            {error && (
                <p className="text-base font-medium text-destructive-foreground">
                    {error}
                </p>
            )}

            {values.pictures.length > 0 && (
                <ul
                    aria-label="Pictures in the main text"
                    className="grid gap-4"
                >
                    {values.pictures.map((picture, index) => (
                        <PictureRow
                            key={picture.id}
                            picture={picture}
                            index={index}
                            saver={saver}
                            pictures={pictures}
                            onSite={onSite}
                            altMax={altMax}
                            onTakeOut={() => takeOut(picture, index)}
                        />
                    ))}
                </ul>
            )}

            <p aria-live="polite" className="sr-only">
                {announcement}
            </p>

            {arriving.length > 0 && (
                <ul aria-label="Pictures on their way" className="grid gap-4">
                    {arriving.map((task) => (
                        <UploadTile
                            key={task.key}
                            task={task}
                            controls={pictures.uploads.controls}
                            noun="picture"
                        />
                    ))}
                </ul>
            )}

            {pictures.unplaced.length > 0 && (
                <div className="grid gap-3" data-slot="unplaced-pictures">
                    <p className="text-base">
                        {pictures.unplaced.length === 1
                            ? 'This picture was added to the page but is not in the text:'
                            : 'These pictures were added to the page but are not in the text:'}
                    </p>
                    <ul className="grid gap-3">
                        {pictures.unplaced.map((photo) => (
                            <li
                                key={photo.id}
                                className="flex flex-wrap items-center gap-4 rounded-xl border border-border p-3"
                            >
                                <Picture
                                    detail={photo}
                                    preview={
                                        pictures.previews[photo.id] ?? null
                                    }
                                    className="h-24 w-32"
                                />
                                <span className="min-w-0 flex-1 text-base break-words">
                                    {photo.alt_text || photo.original_name}
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className={TOUCH}
                                    onClick={() => putBack(photo.id)}
                                >
                                    Put it in the text
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    className={TOUCH}
                                    onClick={() =>
                                        saver.setValues((current) => ({
                                            ...current,
                                            removed_pictures: [
                                                ...current.removed_pictures,
                                                photo.id,
                                            ],
                                        }))
                                    }
                                >
                                    Remove
                                </Button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {pictures.removed.length > 0 && (
                <RemovedPhotos
                    photos={pictures.removed}
                    onRestore={putBack}
                    noun="picture"
                    restoreLabel="Put back"
                    nameOf={(photo) => photo.alt_text || photo.original_name}
                    description={
                        onSite
                            ? 'Removed pictures are kept. Put one back and it goes at the end of the text; it is on the site again once you save.'
                            : 'Removed pictures are kept. Put one back and it goes at the end of the text.'
                    }
                />
            )}
        </section>
    );
}

function PictureRow({
    picture,
    index,
    saver,
    pictures,
    onSite,
    altMax,
    onTakeOut,
}: {
    picture: PagePicture;
    index: number;
    saver: RecordSaver<PageValues>;
    pictures: PagePictures;
    onSite: boolean;
    altMax: number;
    onTakeOut: () => void;
}) {
    const chooser = useRef<HTMLInputElement>(null);
    const detail = pictures.known.get(picture.id) ?? null;
    const name = `Picture ${index + 1}`;
    const altError = saver.errors[`pictures.${index}.alt_text`];
    const otherError = saver.errors[`pictures.${index}.id`];
    const waiting = detail?.standing === 'staged';
    const replacing = pictures.uploads.uploads.find(
        (task) => task.replaces === picture.id,
    );

    return (
        <li
            data-slot="page-picture"
            data-photo-id={picture.id}
            aria-label={name}
            className="grid gap-4 rounded-xl border border-border bg-card p-4 text-card-foreground sm:grid-cols-[12rem_minmax(0,1fr)]"
        >
            <div className="grid content-start gap-2">
                <Picture
                    detail={detail}
                    preview={pictures.previews[picture.id] ?? null}
                    className="h-40 w-full"
                    alt={picture.alt_text}
                />
                {onSite && waiting && (
                    <span className="justify-self-start rounded-full border border-border bg-muted px-3 py-1 text-sm font-medium">
                        Not on the site until you save
                    </span>
                )}
                <SizesState
                    detail={detail}
                    onTryAgain={() =>
                        void pictures.uploads.tryAgainSizes(picture.id)
                    }
                />
                {replacing && (
                    <UploadProgress
                        task={replacing}
                        controls={pictures.uploads.controls}
                        noun="picture"
                    />
                )}
            </div>

            <div className="grid min-w-0 content-start gap-4">
                <h4
                    id={`picture-${picture.id}-heading`}
                    tabIndex={-1}
                    className="rounded-sm text-lg font-semibold outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                >
                    {name}
                </h4>
                {otherError && (
                    <p className="text-base font-medium text-destructive-foreground">
                        {otherError}
                    </p>
                )}
                <Field
                    id={`picture-${picture.id}-alt`}
                    label="What the picture shows"
                    hint={ALT_HINT}
                    error={altError}
                >
                    <textarea
                        rows={2}
                        value={picture.alt_text}
                        maxLength={altMax}
                        className={TEXTAREA_CLASS}
                        onChange={(event) =>
                            pictures.setAlt(picture.id, event.target.value)
                        }
                    />
                </Field>
                <div className="flex flex-wrap gap-2">
                    <input
                        ref={chooser}
                        type="file"
                        accept={PHOTO_ACCEPT}
                        className="sr-only"
                        tabIndex={-1}
                        aria-hidden="true"
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';

                            if (file) {
                                pictures.replace(picture.id, file);
                            }
                        }}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        disabled={Boolean(replacing)}
                        aria-label={`Replace ${name}`}
                        onClick={() => chooser.current?.click()}
                    >
                        <Replace aria-hidden="true" />
                        Replace
                    </Button>
                    <Button
                        id={`picture-${picture.id}-remove`}
                        type="button"
                        variant="outline"
                        className={cn(TOUCH)}
                        aria-label={`Remove ${name}`}
                        onClick={onTakeOut}
                    >
                        <Trash2 aria-hidden="true" />
                        Remove
                    </Button>
                </div>
            </div>
        </li>
    );
}
