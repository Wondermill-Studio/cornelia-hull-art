import {
    ArrowDown,
    ArrowUp,
    CircleAlert,
    ImageIcon,
    ImagePlus,
    LoaderCircle,
    Replace,
    RotateCcw,
    Trash2,
    Upload,
    X,
} from 'lucide-react';
import type { DragEvent } from 'react';
import { useId, useRef, useState } from 'react';
import { Field } from '@/components/studio';
import { DecisionDialog } from '@/components/studio/decision-dialog';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import type { StudioPhoto } from '@/lib/photos/upload';
import { cn } from '@/lib/utils';
import { FIELD_IDS } from './sections';
import type { ArtworkLimits, PhotoItem } from './types';
import type { ArtworkEditor, UploadTask } from './use-artwork-editor';

/** What a photo field accepts from the computer's file chooser. */
const ACCEPT = 'image/*,.heic,.heif';

/** Moves a photo's tile within the list by dragging. */
const DRAG_TYPE = 'application/x-studio-photo';

export const TEXTAREA_CLASS = cn(
    'w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground',
    'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring',
    'aria-invalid:border-destructive',
);

/** Buttons in the studio's forms are at least 44px tall to touch. */
export const TOUCH = 'min-h-11 text-base';

function hasFiles(event: DragEvent): boolean {
    return Array.from(event.dataTransfer.types).includes('Files');
}

/**
 * The photos of a piece (plan section 6): add several at once by choosing or
 * dropping them, each sent on its own with its progress; label, describe,
 * reorder (drag, or Move up and Move down), replace and remove each one;
 * Removed photos with Restore. Nothing is ever cropped: every picture is
 * shown whole in a box of its own shape.
 */
export function PhotosField({
    editor,
    limits,
    suggestions,
}: {
    editor: ArtworkEditor;
    limits: ArtworkLimits;
    suggestions: string[];
}) {
    const { values, saver } = editor;
    const chooser = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);
    const [dragging, setDragging] = useState<number | null>(null);
    const [announcement, setAnnouncement] = useState('');
    const listId = useId();
    const error = saver.errors.photos ?? saver.errors.removed_photos;

    const choose = (files: FileList | null) => {
        if (files && files.length > 0) {
            editor.addFiles(Array.from(files));
        }
    };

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
                    {Math.round(limits.photoBytes / 1_000_000)} MB each. You can
                    choose several at once.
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
                                editor={editor}
                            />
                        ))}
                </ul>
            )}

            {values.photos.length > 0 ? (
                <ol
                    id={listId}
                    aria-label="Photos of this piece"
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
                            replacing={replacing(item.id)}
                            dragging={dragging === item.id}
                            onMove={(to) => move(item, to)}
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

            <p aria-live="polite" className="sr-only">
                {announcement}
            </p>

            {editor.waiting.length > 0 && (
                <section
                    aria-labelledby="photos-waiting"
                    className="rounded-xl border border-border p-5"
                >
                    <h4 id="photos-waiting" className="text-lg font-semibold">
                        Photos added earlier, not saved yet
                    </h4>
                    <p className="mt-1 text-base text-muted-foreground">
                        These were added to the piece but never saved, so they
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
                                    onClick={() =>
                                        editor.restorePhoto(photo.id)
                                    }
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
                <RemovedPhotos editor={editor} photos={editor.removed} />
            )}

            <DecisionDialog
                open={editor.duplicate !== null}
                title={editor.duplicate?.question ?? ''}
                description="The photo you just added is the same file as one this piece already has."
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

/**
 * A photograph shown whole: its own shape, fitted inside the box, never cut.
 * The studio's private small size once it exists, the browser's own picture
 * of the file until then.
 */
export function Picture({
    detail,
    preview,
    className,
    size = 'thumbnail',
    alt = '',
}: {
    detail: StudioPhoto | null;
    preview: string | null;
    className?: string;
    size?: 'thumbnail' | 'gallery';
    alt?: string;
}) {
    const made = detail?.sizes[size] ?? detail?.sizes.thumbnail;
    const src = made?.url ?? preview;
    const width = made?.width ?? detail?.width;
    const height = made?.height ?? detail?.height;

    return (
        <div
            data-slot="photo-picture"
            className={cn(
                'flex shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted',
                className,
            )}
        >
            {src ? (
                <img
                    src={src}
                    alt={alt}
                    width={width}
                    height={height}
                    loading="lazy"
                    decoding="async"
                    className="block h-auto max-h-full w-auto max-w-full object-contain"
                />
            ) : (
                <ImageIcon
                    aria-hidden="true"
                    className="size-10 text-muted-foreground"
                />
            )}
        </div>
    );
}

function SizesState({
    detail,
    onTryAgain,
}: {
    detail: StudioPhoto | null;
    onTryAgain: () => void;
}) {
    if (!detail) {
        return null;
    }

    if (
        detail.sizes_state === 'pending' ||
        detail.sizes_state === 'regenerating'
    ) {
        return (
            <p
                data-slot="photo-preparing"
                className="flex items-center gap-2 text-base text-muted-foreground"
            >
                <LoaderCircle
                    aria-hidden="true"
                    className="size-5 motion-safe:animate-spin"
                />
                Preparing…
            </p>
        );
    }

    if (detail.sizes_state === 'failed' || detail.sizes_message) {
        return (
            <div className="space-y-2" data-slot="photo-failed">
                <p className="flex items-start gap-2 text-base font-medium text-destructive-foreground">
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{detail.sizes_message}</span>
                </p>
                <Button
                    type="button"
                    variant="outline"
                    className={TOUCH}
                    onClick={onTryAgain}
                >
                    <RotateCcw aria-hidden="true" />
                    Try again
                </Button>
            </div>
        );
    }

    return null;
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
    replacing,
    dragging,
    onMove,
    onDragStart,
    onDragEnd,
    onDropHere,
}: {
    item: PhotoItem;
    index: number;
    count: number;
    detail: StudioPhoto | null;
    preview: string | null;
    editor: ArtworkEditor;
    limits: ArtworkLimits;
    suggestions: string[];
    replacing: UploadTask | undefined;
    dragging: boolean;
    onMove: (to: number) => void;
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
            onDragStart={(event) => {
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
                    <UploadProgress task={replacing} editor={editor} />
                )}
            </div>

            <div className="grid min-w-0 content-start gap-4">
                <h4 className="text-lg font-semibold break-words">
                    {name}
                    {item.label.trim() !== '' && (
                        <span className="font-normal text-muted-foreground">
                            {' '}
                            · {item.label}
                        </span>
                    )}
                </h4>

                {otherError && (
                    <p className="text-base font-medium text-destructive-foreground">
                        {otherError}
                    </p>
                )}

                <Field
                    id={`photo-${item.id}-label`}
                    label="Label"
                    hint="Which view this is, such as Front, Reverse or Detail."
                    error={labelError}
                    optional
                >
                    <Input
                        value={item.label}
                        list={suggestionsId}
                        maxLength={limits.photoLabel}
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
                    id={`photo-${item.id}-alt`}
                    label="What the photo shows"
                    hint="For people who cannot see it; their computer reads it aloud. For example: “The front of the stone: a fox asleep in long grass.” Needed before the piece goes on the site."
                    error={altError}
                >
                    <textarea
                        rows={2}
                        value={item.alt_text}
                        maxLength={limits.altText}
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
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        aria-label={`Remove: ${name.toLowerCase()}`}
                        onClick={() => editor.removePhoto(item.id)}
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

function UploadProgress({
    task,
    editor,
}: {
    task: UploadTask;
    editor: ArtworkEditor;
}) {
    const percent = Math.round(task.progress * 100);
    const active = task.status === 'sending' || task.status === 'waiting';

    return (
        <div
            className="grid gap-2"
            data-slot="upload-state"
            data-status={task.status}
        >
            {active ? (
                <>
                    <p className="text-base">
                        {task.status === 'waiting'
                            ? 'Waiting to be sent…'
                            : `Sending… ${percent}%`}
                    </p>
                    <div
                        role="progressbar"
                        aria-label={`Sending ${task.file.name}`}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={percent}
                        className="h-2 w-full overflow-hidden rounded-full bg-muted"
                    >
                        <div
                            className="h-full bg-primary transition-[width]"
                            style={{ width: `${percent}%` }}
                        />
                    </div>
                </>
            ) : (
                task.message && (
                    <p
                        role="alert"
                        className="flex items-start gap-2 text-base font-medium text-destructive-foreground"
                    >
                        <CircleAlert
                            aria-hidden="true"
                            className="mt-0.5 size-5 shrink-0"
                        />
                        <span>{task.message}</span>
                    </p>
                )
            )}
            <div className="flex flex-wrap gap-2">
                {active && (
                    <Button
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        onClick={() => editor.cancelUpload(task.key)}
                    >
                        <X aria-hidden="true" />
                        Stop sending
                    </Button>
                )}
                {(task.status === 'failed' || task.status === 'cancelled') && (
                    <Button
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        onClick={() => editor.retryUpload(task.key)}
                    >
                        <RotateCcw aria-hidden="true" />
                        Try again
                    </Button>
                )}
                {!active && (
                    <Button
                        type="button"
                        variant="ghost"
                        className={TOUCH}
                        onClick={() => editor.dismissUpload(task.key)}
                    >
                        {task.status === 'refused' ? 'OK' : 'Forget this photo'}
                    </Button>
                )}
            </div>
        </div>
    );
}

function UploadTile({
    task,
    editor,
}: {
    task: UploadTask;
    editor: ArtworkEditor;
}) {
    return (
        <li
            data-slot="upload-tile"
            data-status={task.status}
            aria-label={task.file.name}
            className="grid gap-4 rounded-xl border border-dashed border-border p-4 sm:grid-cols-[14rem_minmax(0,1fr)]"
        >
            <div className="flex h-40 items-center justify-center overflow-hidden rounded-lg bg-muted">
                {task.preview && task.status !== 'refused' ? (
                    <img
                        src={task.preview}
                        alt=""
                        className="block h-auto max-h-full w-auto max-w-full object-contain"
                    />
                ) : (
                    <ImageIcon
                        aria-hidden="true"
                        className="size-10 text-muted-foreground"
                    />
                )}
            </div>
            <div className="grid min-w-0 content-start gap-3">
                <p className="text-lg font-semibold break-words">
                    {task.file.name}
                </p>
                <UploadProgress task={task} editor={editor} />
            </div>
        </li>
    );
}

function RemovedPhotos({
    editor,
    photos,
}: {
    editor: ArtworkEditor;
    photos: StudioPhoto[];
}) {
    const [open, setOpen] = useState(false);

    return (
        <Collapsible open={open} onOpenChange={setOpen}>
            <CollapsibleTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    className={cn(TOUCH, 'justify-self-start')}
                >
                    <Trash2 aria-hidden="true" />
                    Removed photos ({photos.length})
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent className="mt-4">
                <p className="text-base text-muted-foreground">
                    Removed photos are kept. Restore one to put it back at the
                    end of the list.
                </p>
                <ul
                    aria-label="Removed photos"
                    className="mt-4 grid gap-3"
                    data-slot="removed-photos"
                >
                    {photos.map((photo) => (
                        <li
                            key={photo.id}
                            data-photo-id={photo.id}
                            className="flex flex-wrap items-center gap-4 rounded-xl border border-border p-3"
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
                                aria-label={`Restore ${photo.label || photo.original_name}`}
                                onClick={() => editor.restorePhoto(photo.id)}
                            >
                                <RotateCcw aria-hidden="true" />
                                Restore
                            </Button>
                        </li>
                    ))}
                </ul>
            </CollapsibleContent>
        </Collapsible>
    );
}
