import {
    ArrowDown,
    ArrowUp,
    CircleAlert,
    ImagePlus,
    LoaderCircle,
    Replace,
    Trash2,
    Upload,
} from 'lucide-react';
import type { DragEvent, PointerEvent, ReactNode } from 'react';
import { useId, useRef, useState } from 'react';
import { Field } from '@/components/studio';
import { DecisionDialog } from '@/components/studio/decision-dialog';
import {
    PHOTO_ACCEPT as ACCEPT,
    Picture,
    RemovedPhotos,
    SizesState,
    TEXTAREA_CLASS,
    TOUCH,
    UploadProgress,
    UploadTile,
} from '@/components/studio/photos/photo-parts';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { StudioPhoto } from '@/lib/photos/upload';
import { cn } from '@/lib/utils';
import { FIELD_IDS } from './sections';
import type { ArtworkLimits, PhotoItem } from './types';
import type { ArtworkEditor, UploadTask } from './use-artwork-editor';

/**
 * What the field needs of an editor: the listed photographs and what can
 * be done to them. A piece's editor and a series' both are one.
 */
export type PhotosEditor = Pick<
    ArtworkEditor,
    | 'onSite'
    | 'addFiles'
    | 'movePhoto'
    | 'setPhotoText'
    | 'removePhoto'
    | 'restorePhoto'
    | 'uploads'
    | 'uploadControls'
    | 'detailOf'
    | 'previews'
    | 'waiting'
    | 'removed'
    | 'duplicate'
    | 'answerDuplicate'
    | 'tryAgainSizes'
> & {
    values: { photos: PhotoItem[] };
    saver: { errors: Record<string, string | undefined> };
};

export type PhotoLimits = Pick<
    ArtworkLimits,
    'photoLabel' | 'photoCaption' | 'altText' | 'photoBytes'
>;

// The shared parts, where the artwork editor has always found them.
export { Picture, TEXTAREA_CLASS, TOUCH };

/** Moves a photo's tile within the list by dragging. */
const DRAG_TYPE = 'application/x-studio-photo';

/** What a press inside a tile belongs to, rather than to the tile. */
const CONTROLS =
    'input, textarea, select, button, a[href], [role="checkbox"], [contenteditable="true"]';

/**
 * A tile is dragged from anywhere on it but its controls: there a press
 * writes, selects words or does what the button says. So the tile is not
 * draggable while the pointer is over one. It is settled on the way there
 * and on the press itself, before the browser looks (a finger is nowhere
 * before its press), and not again until the press is over: words selected
 * past the edge of their field are still being selected.
 *
 * Written to the element, not to React's state, so that it holds by the
 * time the browser decides whether the press is a drag.
 */
function settleDraggable(event: PointerEvent<HTMLElement>) {
    if (event.type === 'pointerover' && event.buttons !== 0) {
        return;
    }

    event.currentTarget.draggable = !isControl(event.target);
}

function isControl(target: EventTarget): boolean {
    const element =
        target instanceof Element ? target : (target as Node).parentElement;

    return element?.closest(CONTROLS) != null;
}

function hasFiles(event: DragEvent): boolean {
    return Array.from(event.dataTransfer.types).includes('Files');
}

/** In place of an announcement: say how the photos on their way are getting on. */
const BATCH = '\u0000batch';

/**
 * The line in the box she chooses photos in: "Sending 2 of 5…" while any
 * are on their way, then how many arrived in the list below, and whether
 * any did not.
 */
function batchLine(
    batch: { total: number; had: number } | null,
    inFlight: number,
    stopped: number,
    count: number,
): string {
    if (batch === null) {
        return '';
    }

    if (inFlight > 0) {
        const at = Math.min(batch.total, batch.total - inFlight + 1);

        return batch.total === 1
            ? 'Sending your photo…'
            : `Sending ${at} of ${batch.total}…`;
    }

    const added = Math.max(0, Math.min(batch.total, count - batch.had));
    const parts: string[] = [];

    if (added > 0) {
        parts.push(
            added === 1
                ? '1 photo added below.'
                : `${added} photos added below.`,
        );
    }

    if (stopped > 0) {
        parts.push(
            stopped === 1
                ? '1 photo was not added. It is below, with what you can do.'
                : `${stopped} photos were not added. They are below, with what you can do.`,
        );
    }

    return parts.join(' ');
}

/**
 * The photos of a piece (plan section 6): add several at once by choosing or
 * dropping them, each sent on its own with its progress; label, describe,
 * reorder (drag, or Move up and Move down), replace and remove each one;
 * Removed photos with Restore. No photograph is ever cropped here: every
 * picture is shown whole in a box of its own shape. (A piece's thumbnail,
 * thumbnail-field.tsx, shows a part of one, and changes no photograph.)
 */
export function PhotosField({
    editor,
    limits,
    suggestions,
    noun = 'piece',
    altExample = 'The front of the stone: a fox asleep in long grass.',
    extra,
}: {
    editor: PhotosEditor;
    limits: PhotoLimits;
    suggestions: string[];
    /** What the photos are of, as the words here name it: "piece", "series". */
    noun?: string;
    /** An example of a description, for the hint. */
    altExample?: string;
    /** More about one photograph, under its description (a series' styles). */
    extra?: (item: PhotoItem, index: number) => ReactNode;
}) {
    const { values, saver } = editor;
    const chooser = useRef<HTMLInputElement>(null);
    const chooseButton = useRef<HTMLButtonElement>(null);
    const [over, setOver] = useState(false);
    const [dragging, setDragging] = useState<number | null>(null);
    const [announcement, setAnnouncement] = useState('');
    const listId = useId();
    const error = saver.errors.photos ?? saver.errors.removed_photos;

    // How the photos she has just chosen are getting on, said in the box
    // she chose them in (she is looking there, and the list they arrive in
    // may be below the window): how many were chosen, and how many photos
    // the list had before them. Nothing here scrolls the page.
    const [batch, setBatch] = useState<{ total: number; had: number } | null>(
        null,
    );
    const adding = editor.uploads.filter((task) => task.replaces === null);
    const inFlight = adding.filter(
        (task) => task.status === 'waiting' || task.status === 'sending',
    ).length;
    const stopped = adding.length - inFlight;

    const choose = (files: FileList | null) => {
        if (files && files.length > 0) {
            const chosen = files.length;
            // More chosen while some are still on their way join the count.
            setBatch((current) =>
                current && inFlight > 0
                    ? { ...current, total: current.total + chosen }
                    : { total: chosen, had: values.photos.length },
            );
            // The field's one live region says it too (below).
            setAnnouncement(BATCH);
            editor.addFiles(Array.from(files));
        }
    };

    const progress = batchLine(batch, inFlight, stopped, values.photos.length);

    const move = (item: PhotoItem, to: number) => {
        editor.movePhoto(item.id, to);
        setAnnouncement(
            to === 0
                ? 'Moved to the start. It is the cover now.'
                : `Moved to position ${to + 1} of ${values.photos.length}.`,
        );
    };

    const replacing = (id: number) =>
        editor.uploads.find((task) => task.replaces === id);

    /** After the list has changed: the focus to an element, or the fallback. */
    const focusLater = (id: string | null) =>
        window.requestAnimationFrame(() => {
            const target = id ? document.getElementById(id) : null;
            (target ?? chooseButton.current)?.focus();
        });

    /**
     * To Removed photos. The focus goes to the photo that takes its place
     * in the list (or the one before, or Choose photos), and it is said.
     */
    const remove = (item: PhotoItem, index: number) => {
        const rest = values.photos.filter((photo) => photo.id !== item.id);
        const next = rest[Math.min(index, rest.length - 1)];
        editor.removePhoto(item.id);
        setAnnouncement(
            `Photo ${index + 1} removed. It is under Removed photos, where Restore puts it back.`,
        );
        focusLater(next ? `photo-${next.id}-remove` : null);
    };

    /** Back to the end of the list; the focus goes to it, and it is said. */
    const restore = (id: number) => {
        const at = values.photos.findIndex((item) => item.id === id);
        editor.restorePhoto(id);
        setAnnouncement(
            `Photo restored. It is photo ${at >= 0 ? at + 1 : values.photos.length + 1} in the list.`,
        );
        focusLater(`photo-${id}-heading`);
    };

    return (
        <div
            id={FIELD_IDS.photos}
            tabIndex={-1}
            data-field="photos"
            className="grid gap-6 outline-none"
        >
            {error && (
                <p className="flex items-start gap-2 text-base font-medium text-destructive-foreground">
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{error}</span>
                </p>
            )}

            <div
                data-slot="photo-drop-zone"
                data-over={over || undefined}
                onDragOver={(event) => {
                    if (hasFiles(event)) {
                        event.preventDefault();
                        setOver(true);
                    }
                }}
                onDragLeave={() => setOver(false)}
                onDrop={(event) => {
                    if (hasFiles(event)) {
                        event.preventDefault();
                        setOver(false);
                        choose(event.dataTransfer.files);
                    }
                }}
                className={cn(
                    'flex flex-col items-center gap-3 rounded-xl border-2 border-dashed border-border px-6 py-8 text-center',
                    over && 'border-ring bg-accent',
                )}
            >
                <ImagePlus
                    aria-hidden="true"
                    className="size-10 text-muted-foreground"
                />
                <p className="text-lg">
                    Drag photos here, or choose them from your computer.
                </p>
                <Button
                    ref={chooseButton}
                    type="button"
                    size="lg"
                    className={TOUCH}
                    onClick={() => chooser.current?.click()}
                >
                    <Upload aria-hidden="true" />
                    Choose photos
                </Button>
                <p className="max-w-prose text-base text-muted-foreground">
                    JPEG, PNG or WebP photos, up to{' '}
                    {Math.round(limits.photoBytes / (1024 * 1024))} MB each. You
                    can choose several at once.
                </p>
                {/* For the eye. A screen reader hears it from the field's
                    one live region, at the start and at the end. */}
                <p
                    data-slot="photo-batch-progress"
                    data-busy={inFlight > 0 || undefined}
                    className={cn(
                        'flex items-center gap-2 text-base font-medium',
                        progress === '' && 'hidden',
                    )}
                >
                    {inFlight > 0 && (
                        <LoaderCircle
                            aria-hidden="true"
                            className="size-5 shrink-0 motion-safe:animate-spin"
                        />
                    )}
                    {progress}
                </p>
                <input
                    ref={chooser}
                    type="file"
                    accept={ACCEPT}
                    multiple
                    className="sr-only"
                    tabIndex={-1}
                    aria-label="Choose photos"
                    data-slot="photo-chooser"
                    onChange={(event) => {
                        choose(event.target.files);
                        event.target.value = '';
                    }}
                />
            </div>

            {editor.uploads.filter((task) => task.replaces === null).length >
                0 && (
                <ul aria-label="Photos being added" className="grid gap-4">
                    {editor.uploads
                        .filter((task) => task.replaces === null)
                        .map((task) => (
                            <UploadTile
                                key={task.key}
                                task={task}
                                controls={editor.uploadControls}
                                noun="photo"
                            />
                        ))}
                </ul>
            )}

            {values.photos.length > 0 ? (
                <ol
                    id={listId}
                    aria-label={`Photos of this ${noun}`}
                    className="grid gap-4"
                    data-slot="photo-list"
                >
                    {values.photos.map((item, index) => (
                        <PhotoTile
                            key={item.id}
                            item={item}
                            index={index}
                            count={values.photos.length}
                            detail={editor.detailOf(item.id)}
                            preview={editor.previews[item.id] ?? null}
                            editor={editor}
                            limits={limits}
                            suggestions={suggestions}
                            noun={noun}
                            altExample={altExample}
                            extra={extra?.(item, index)}
                            replacing={replacing(item.id)}
                            dragging={dragging === item.id}
                            onMove={(to) => move(item, to)}
                            onRemove={() => remove(item, index)}
                            onDragStart={() => setDragging(item.id)}
                            onDragEnd={() => setDragging(null)}
                            onDropHere={(id) => {
                                const from = values.photos.findIndex(
                                    (photo) => photo.id === id,
                                );
                                const dragged = values.photos[from];

                                if (dragged && from !== index) {
                                    move(dragged, index);
                                }

                                setDragging(null);
                            }}
                        />
                    ))}
                </ol>
            ) : (
                editor.uploads.length === 0 && (
                    <p className="text-base text-muted-foreground">
                        No photos yet.
                    </p>
                )
            )}

            {/* The one live region of the field: what a move, a removal
                or a restore did, and photos on their way (once when they
                start and once when they have arrived, not at every one). */}
            <p aria-live="polite" className="sr-only">
                {announcement === BATCH
                    ? inFlight > 0 && batch
                        ? batch.total === 1
                            ? 'Sending your photo…'
                            : `Sending ${batch.total} photos…`
                        : progress
                    : announcement}
            </p>

            {editor.waiting.length > 0 && (
                <section
                    aria-labelledby="photos-waiting"
                    className="rounded-xl border border-border p-5"
                >
                    <h3 id="photos-waiting" className="text-lg font-semibold">
                        Photos added earlier, not saved yet
                    </h3>
                    <p className="mt-1 text-base text-muted-foreground">
                        These were added to the {noun} but never saved, so they
                        are not on the site. Use them, or remove them.
                    </p>
                    <ul className="mt-4 grid gap-3">
                        {editor.waiting.map((photo) => (
                            <li
                                key={photo.id}
                                className="flex flex-wrap items-center gap-4"
                            >
                                <Picture
                                    detail={photo}
                                    preview={null}
                                    className="h-24 w-32"
                                />
                                <span className="min-w-0 flex-1 text-base break-words">
                                    {photo.label || photo.original_name}
                                </span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className={TOUCH}
                                    onClick={() => restore(photo.id)}
                                >
                                    Use this photo
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    className={TOUCH}
                                    onClick={() => editor.removePhoto(photo.id)}
                                >
                                    Remove
                                </Button>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {editor.removed.length > 0 && (
                <RemovedPhotos
                    photos={editor.removed}
                    onRestore={restore}
                    noun="photo"
                    description="Removed photos are kept. Restore one to put it back at the end of the list."
                />
            )}

            <DecisionDialog
                open={editor.duplicate !== null}
                title={editor.duplicate?.question ?? ''}
                description={`The photo you just added is the same file as one this ${noun} already has.`}
                choices={[
                    {
                        label: 'Remove the new copy',
                        onChoose: () => editor.answerDuplicate(false),
                    },
                    {
                        label: 'Keep both',
                        tone: 'primary',
                        recommended: true,
                        onChoose: () => editor.answerDuplicate(true),
                    },
                ]}
            />
        </div>
    );
}

function PhotoTile({
    item,
    index,
    count,
    detail,
    preview,
    editor,
    limits,
    suggestions,
    noun,
    altExample,
    extra,
    replacing,
    dragging,
    onMove,
    onRemove,
    onDragStart,
    onDragEnd,
    onDropHere,
}: {
    item: PhotoItem;
    index: number;
    count: number;
    detail: StudioPhoto | null;
    preview: string | null;
    editor: PhotosEditor;
    limits: PhotoLimits;
    suggestions: string[];
    noun: string;
    altExample: string;
    extra: ReactNode;
    replacing: UploadTask | undefined;
    dragging: boolean;
    onMove: (to: number) => void;
    onRemove: () => void;
    onDragStart: () => void;
    onDragEnd: () => void;
    onDropHere: (id: number) => void;
}) {
    const { saver, onSite } = editor;
    const replaceChooser = useRef<HTMLInputElement>(null);
    const upRef = useRef<HTMLButtonElement>(null);
    const downRef = useRef<HTMLButtonElement>(null);
    const [dropTarget, setDropTarget] = useState(false);
    const suggestionsId = `photo-${item.id}-suggestions`;
    const name = `Photo ${index + 1}`;
    const staged = detail?.standing === 'staged' || item.replaces !== null;
    const labelError = saver.errors[`photos.${index}.label`];
    const captionError = saver.errors[`photos.${index}.caption`];
    const altError = saver.errors[`photos.${index}.alt_text`];
    const otherError =
        saver.errors[`photos.${index}.id`] ??
        saver.errors[`photos.${index}.replaces`];

    const moveBy = (delta: number) => {
        const to = index + delta;
        onMove(to);
        // The moved tile keeps the focus; at either end, the other button.
        window.requestAnimationFrame(() => {
            if (to === 0) {
                downRef.current?.focus();
            } else if (to === count - 1) {
                upRef.current?.focus();
            }
        });
    };

    return (
        <li
            data-slot="photo-tile"
            data-photo-id={item.id}
            draggable
            onPointerOver={settleDraggable}
            onPointerDownCapture={settleDraggable}
            onDragStart={(event) => {
                // Words selected in a field and carried off: the browser's
                // own drag, of the words and not of the photo.
                if (isControl(event.target)) {
                    return;
                }

                event.dataTransfer.setData(DRAG_TYPE, String(item.id));
                event.dataTransfer.effectAllowed = 'move';
                onDragStart();
            }}
            onDragEnd={onDragEnd}
            onDragOver={(event) => {
                if (Array.from(event.dataTransfer.types).includes(DRAG_TYPE)) {
                    event.preventDefault();
                    setDropTarget(true);
                }
            }}
            onDragLeave={() => setDropTarget(false)}
            onDrop={(event) => {
                const id = Number(event.dataTransfer.getData(DRAG_TYPE));
                setDropTarget(false);

                if (id) {
                    event.preventDefault();
                    onDropHere(id);
                }
            }}
            aria-label={name}
            className={cn(
                'grid gap-4 rounded-xl border border-border bg-card p-4 text-card-foreground sm:grid-cols-[14rem_minmax(0,1fr)]',
                dragging && 'opacity-60',
                dropTarget && 'border-ring ring-[3px] ring-ring',
            )}
        >
            <div className="grid content-start gap-2">
                <Picture
                    detail={detail}
                    preview={preview}
                    className="h-48 w-full sm:h-44"
                    alt={item.alt_text}
                />
                <div className="flex flex-wrap items-center gap-2 text-sm">
                    {index === 0 && (
                        <span className="rounded-full border border-primary bg-primary px-3 py-1 font-medium text-primary-foreground">
                            Cover
                        </span>
                    )}
                    {onSite && staged && (
                        <span className="rounded-full border border-border bg-muted px-3 py-1 font-medium">
                            Not on the site until you save
                        </span>
                    )}
                </div>
                <SizesState
                    detail={detail}
                    onTryAgain={() => void editor.tryAgainSizes(item.id)}
                />
                {replacing && (
                    <UploadProgress
                        task={replacing}
                        controls={editor.uploadControls}
                        noun="photo"
                    />
                )}
            </div>

            <div className="grid min-w-0 content-start gap-4">
                <h3
                    id={`photo-${item.id}-heading`}
                    tabIndex={-1}
                    className="rounded-sm text-lg font-semibold break-words outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                >
                    {name}
                    {item.label.trim() !== '' && (
                        <span className="font-normal text-muted-foreground">
                            {' '}
                            · {item.label}
                        </span>
                    )}
                </h3>

                {otherError && (
                    <p className="text-base font-medium text-destructive-foreground">
                        {otherError}
                    </p>
                )}

                <Field
                    id={`photo-${item.id}-label`}
                    label="Label, for you only"
                    hint="A private name to tell your photos apart. Visitors never see it."
                    error={labelError}
                    optional
                >
                    <Input
                        value={item.label}
                        list={suggestionsId}
                        maxLength={limits.photoLabel}
                        placeholder="e.g. Detail or Signature"
                        autoComplete="off"
                        className="h-11"
                        onChange={(event) =>
                            editor.setPhotoText(
                                item.id,
                                'label',
                                event.target.value,
                            )
                        }
                    />
                </Field>
                <datalist id={suggestionsId}>
                    {suggestions.map((suggestion) => (
                        <option key={suggestion} value={suggestion} />
                    ))}
                </datalist>

                <Field
                    id={`photo-${item.id}-caption`}
                    label="Caption on the site"
                    hint="A few words visitors see under the photo on the piece’s page. Leave it empty for none."
                    error={captionError}
                    optional
                >
                    <Input
                        value={item.caption}
                        maxLength={limits.photoCaption}
                        autoComplete="off"
                        className="h-11"
                        onChange={(event) =>
                            editor.setPhotoText(
                                item.id,
                                'caption',
                                event.target.value,
                            )
                        }
                    />
                </Field>

                <Field
                    id={`photo-${item.id}-alt`}
                    label="What the photo shows"
                    hint={`One sentence for visitors who cannot see the photo; their computer reads it aloud. Needed before the ${noun} goes on the site.`}
                    error={altError}
                >
                    <textarea
                        rows={2}
                        value={item.alt_text}
                        maxLength={limits.altText}
                        placeholder={`e.g. ${altExample}`}
                        className={TEXTAREA_CLASS}
                        onChange={(event) =>
                            editor.setPhotoText(
                                item.id,
                                'alt_text',
                                event.target.value,
                            )
                        }
                    />
                </Field>

                {extra}

                <div className="flex flex-wrap gap-2">
                    <Button
                        ref={upRef}
                        id={`photo-${item.id}-up`}
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        disabled={index === 0}
                        aria-label={`Move up: ${name.toLowerCase()}`}
                        onClick={() => moveBy(-1)}
                    >
                        <ArrowUp aria-hidden="true" />
                        Move up
                    </Button>
                    <Button
                        ref={downRef}
                        id={`photo-${item.id}-down`}
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        disabled={index === count - 1}
                        aria-label={`Move down: ${name.toLowerCase()}`}
                        onClick={() => moveBy(1)}
                    >
                        <ArrowDown aria-hidden="true" />
                        Move down
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        disabled={replacing !== undefined}
                        aria-label={`Replace: ${name.toLowerCase()}`}
                        onClick={() => replaceChooser.current?.click()}
                    >
                        <Replace aria-hidden="true" />
                        Replace
                    </Button>
                    <Button
                        id={`photo-${item.id}-remove`}
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        aria-label={`Remove: ${name.toLowerCase()}`}
                        onClick={onRemove}
                    >
                        <Trash2 aria-hidden="true" />
                        Remove
                    </Button>
                    <input
                        ref={replaceChooser}
                        type="file"
                        accept={ACCEPT}
                        className="sr-only"
                        tabIndex={-1}
                        aria-label={`Choose a photo to replace ${name.toLowerCase()}`}
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';

                            if (file) {
                                editor.addFiles([file], item.id);
                            }
                        }}
                    />
                </div>
            </div>
        </li>
    );
}
