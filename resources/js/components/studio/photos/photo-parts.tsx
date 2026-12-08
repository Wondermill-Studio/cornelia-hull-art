import {
    CircleAlert,
    ImageIcon,
    LoaderCircle,
    RotateCcw,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import type { StudioPhoto } from '@/lib/photos/upload';
import { cn } from '@/lib/utils';
import type {
    PhotoNoun,
    UploadControls,
    UploadTask,
} from './use-photo-uploads';

/**
 * The parts of a photograph in the studio, shared by a piece's photos
 * (components/studio/artwork/photos-field.tsx) and a page's pictures
 * (components/studio/pages/pictures-field.tsx): the picture shown whole,
 * "Preparing…" with Try again, a file being sent with its progress, and the
 * removed ones with a way back. Each says "photo" or "picture" (`noun`).
 */

/** What a photo field accepts from the computer's file chooser. */
export const PHOTO_ACCEPT = 'image/*,.heic,.heif';

export const TEXTAREA_CLASS = cn(
    'w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground',
    'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring',
    'aria-invalid:border-destructive',
);

/** Buttons in the studio's forms are at least 44px tall to touch. */
export const TOUCH = 'min-h-11 text-base';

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

/** "Preparing…" while the sizes are made; the reason and Try again if they could not be. */
export function SizesState({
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

/** A file on its way: progress and Stop sending; then the reason, Try again or Forget it. */
export function UploadProgress<C>({
    task,
    controls,
    noun,
}: {
    task: UploadTask<C>;
    controls: UploadControls;
    noun: PhotoNoun;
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
                        onClick={() => controls.cancelUpload(task.key)}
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
                        onClick={() => controls.retryUpload(task.key)}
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
                        onClick={() => controls.dismissUpload(task.key)}
                    >
                        {task.status === 'refused'
                            ? 'OK'
                            : `Forget this ${noun}`}
                    </Button>
                )}
            </div>
        </div>
    );
}

/** A file on its way, with the browser's own picture of it. */
export function UploadTile<C>({
    task,
    controls,
    noun,
}: {
    task: UploadTask<C>;
    controls: UploadControls;
    noun: PhotoNoun;
}) {
    return (
        <li
            data-slot="upload-tile"
            data-status={task.status}
            aria-label={task.file.name}
            className="grid gap-4 rounded-xl border border-dashed border-border p-4 sm:grid-cols-[14rem_minmax(0,1fr)]"
        >
            <UploadPreview task={task} className="h-40" />
            <div className="grid min-w-0 content-start gap-3">
                <p className="text-lg font-semibold break-words">
                    {task.file.name}
                </p>
                <UploadProgress task={task} controls={controls} noun={noun} />
            </div>
        </li>
    );
}

/** The browser's own picture of a file being sent, whole. */
export function UploadPreview<C>({
    task,
    className,
}: {
    task: UploadTask<C>;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'flex items-center justify-center overflow-hidden rounded-lg bg-muted',
                className,
            )}
        >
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
    );
}

/**
 * The removed photographs, folded away, each with its way back.
 */
export function RemovedPhotos({
    photos,
    onRestore,
    noun,
    description,
    restoreLabel = 'Restore',
    nameOf = (photo) => photo.label || photo.original_name,
}: {
    photos: StudioPhoto[];
    onRestore: (id: number) => void;
    noun: PhotoNoun;
    description: string;
    restoreLabel?: string;
    /** How each is named on its row and its button. */
    nameOf?: (photo: StudioPhoto) => string;
}) {
    const [open, setOpen] = useState(false);
    const title = `Removed ${noun}s`;

    return (
        <Collapsible open={open} onOpenChange={setOpen}>
            <CollapsibleTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    className={cn(TOUCH, 'justify-self-start')}
                >
                    <Trash2 aria-hidden="true" />
                    {title} ({photos.length})
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent className="mt-4">
                <p className="text-base text-muted-foreground">{description}</p>
                <ul
                    aria-label={title}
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
                                {nameOf(photo)}
                            </span>
                            <Button
                                type="button"
                                variant="outline"
                                className={TOUCH}
                                aria-label={`${restoreLabel} ${nameOf(photo)}`}
                                onClick={() => onRestore(photo.id)}
                            >
                                <RotateCcw aria-hidden="true" />
                                {restoreLabel}
                            </Button>
                        </li>
                    ))}
                </ul>
            </CollapsibleContent>
        </Collapsible>
    );
}
