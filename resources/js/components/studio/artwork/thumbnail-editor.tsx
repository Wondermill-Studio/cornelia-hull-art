import { ChevronDown, RotateCcw } from 'lucide-react';
import type { KeyboardEvent, PointerEvent } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { TOUCH } from '@/components/studio/photos/photo-parts';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import {
    cropRatio,
    handles,
    move,
    presetRatio,
    presets,
    resize,
    sameCrop,
    toPixels,
    withPixel,
    withPreset,
} from '@/lib/thumbnail/crop';
import type { Crop, Handle, Preset, Size } from '@/lib/thumbnail/crop';
import { maskOptions, maskOutline, maskStyle } from '@/lib/thumbnail/mask';
import type { MaskType, ThumbnailMask } from '@/lib/thumbnail/mask';
import { cn } from '@/lib/utils';

/** What the editor changes: the rest of a thumbnail is not its business. */
export type ThumbnailDraft = {
    crop: Crop;
    preset: Preset;
    mask: ThumbnailMask | null;
};

type ThumbnailEditorProps = {
    open: boolean;
    /** The photograph the thumbnail is cut from: an address the studio may show, and its own size the right way up. */
    photo: { src: string; alt: string } & Size;
    /** What the editor opens with, and what Reset returns to. */
    initial: ThumbnailDraft;
    onCancel: () => void;
    onUse: (draft: ThumbnailDraft) => void;
};

/** How far an arrow key goes, as a fraction of the photograph. */
function keyStep(event: KeyboardEvent): number {
    return event.altKey ? 0.001 : event.shiftKey ? 0.1 : 0.01;
}

/** The direction of an arrow key, or null for any other key. */
function arrow(event: KeyboardEvent): { dx: number; dy: number } | null {
    const step = keyStep(event);

    switch (event.key) {
        case 'ArrowLeft':
            return { dx: -step, dy: 0 };
        case 'ArrowRight':
            return { dx: step, dy: 0 };
        case 'ArrowUp':
            return { dx: 0, dy: -step };
        case 'ArrowDown':
            return { dx: 0, dy: step };
        default:
            return null;
    }
}

const handleNames: Record<Handle, string> = {
    nw: 'Top left corner',
    n: 'Top edge',
    ne: 'Top right corner',
    e: 'Right edge',
    se: 'Bottom right corner',
    s: 'Bottom edge',
    sw: 'Bottom left corner',
    w: 'Left edge',
};

/** Where each handle sits on the crop box, and the pointer it shows. */
const handlePlaces: Record<Handle, string> = {
    nw: 'left-0 top-0 cursor-nwse-resize',
    n: 'left-1/2 top-0 cursor-ns-resize',
    ne: 'left-full top-0 cursor-nesw-resize',
    e: 'left-full top-1/2 cursor-ew-resize',
    se: 'left-full top-full cursor-nwse-resize',
    s: 'left-1/2 top-full cursor-ns-resize',
    sw: 'left-0 top-full cursor-nesw-resize',
    w: 'left-0 top-1/2 cursor-ew-resize',
};

const percent = (fraction: number) => `${fraction * 100}%`;

/**
 * The thumbnail editor: the whole photograph with a crop box on it, and
 * beside it the thumbnail that box makes. Both are drawn from one crop, in
 * fractions of the photograph (lib/thumbnail/crop.ts), and both change it,
 * so they cannot disagree and the crop is the same at any size of the
 * window. Nothing here touches the photograph or saves anything: "Use this
 * thumbnail" hands the crop to the piece's form, which saves by its own
 * rules.
 *
 * Every pointer action has another way: the crop box, its handles and the
 * preview take the arrow keys (Shift for larger steps, Alt for fine ones),
 * and the four number fields give exact pixels.
 *
 * The window never grows past the screen: its heading and its buttons stay
 * put and only the middle scrolls. The photograph, whole, takes the height
 * the window has left; the thumbnail beside it is kept small enough that
 * Shape and Mask under it are in view with it, so choosing one never moves
 * a picture out of view (on a small laptop everything but the hints and
 * the exact numbers is in view at once). Cancel closes it as it says.
 * Escape and the cross are easy to press by accident: after a change they
 * ask first, and never throw the change away by themselves.
 */
export function ThumbnailEditor({
    open,
    photo,
    initial,
    onCancel,
    onUse,
}: ThumbnailEditorProps) {
    const [draft, setDraft] = useState<ThumbnailDraft>(initial);
    const { crop, preset, mask } = draft;
    const id = useId();
    const design = useRef<HTMLDivElement>(null);
    const drag = useRef<{
        pointer: number;
        x: number;
        y: number;
        crop: Crop;
        width: number;
        height: number;
    } | null>(null);
    const image: Size = { width: photo.width, height: photo.height };
    const ratio = presetRatio(preset, image);
    const pixels = toPixels(crop, image);
    const changed =
        !sameCrop(crop, initial.crop) ||
        preset !== initial.preset ||
        (mask?.type ?? null) !== (initial.mask?.type ?? null);

    // Escape or the cross after a change: the buttons give way to a
    // question, with the keyboard on "Keep editing".
    const [asking, setAsking] = useState(false);
    const [exact, setExact] = useState(false);
    const keep = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (asking) {
            keep.current?.focus();
        }
    }, [asking]);

    // "Keep editing" puts the keyboard back where it was when she was asked.
    const before = useRef<HTMLElement | null>(null);
    const keepEditing = () => {
        const back = before.current;
        setAsking(false);
        window.requestAnimationFrame(() =>
            (back?.isConnected
                ? back
                : design.current?.querySelector<HTMLElement>(
                      '[data-slot="thumbnail-crop"]',
                  )
            )?.focus(),
        );
    };

    const dismiss = () => {
        if (asking) {
            // Escape again answers "Keep editing": nothing is lost by a key.
            keepEditing();
        } else if (changed) {
            before.current =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
            setAsking(true);
        } else {
            onCancel();
        }
    };

    const setCrop = (next: Crop) =>
        setDraft((current) => ({ ...current, crop: next }));

    /** A drag begins: where the pointer and the crop are, and how large the pane is now. */
    const begin = (
        event: PointerEvent<HTMLElement>,
        within: HTMLElement | null,
    ) => {
        if (
            !within ||
            !event.isPrimary ||
            (event.pointerType === 'mouse' && event.button !== 0)
        ) {
            return;
        }

        const box = within.getBoundingClientRect();

        if (box.width === 0 || box.height === 0) {
            return;
        }

        event.preventDefault();
        event.currentTarget.focus();
        event.currentTarget.setPointerCapture(event.pointerId);
        drag.current = {
            pointer: event.pointerId,
            x: event.clientX,
            y: event.clientY,
            crop,
            width: box.width,
            height: box.height,
        };
    };

    /** How far the pointer has gone since the drag began, as fractions of the pane. */
    const travelled = (event: PointerEvent<HTMLElement>) => {
        const start = drag.current;

        if (!start || start.pointer !== event.pointerId) {
            return null;
        }

        return {
            start: start.crop,
            dx: (event.clientX - start.x) / start.width,
            dy: (event.clientY - start.y) / start.height,
        };
    };

    const end = (event: PointerEvent<HTMLElement>) => {
        if (drag.current?.pointer === event.pointerId) {
            drag.current = null;
        }
    };

    /** In "Free", Shift keeps the shape the box had when the drag began. */
    const ratioFor = (start: Crop, shift: boolean) =>
        ratio ?? (shift ? cropRatio(start, image) : null);

    const choosePreset = (value: string) => {
        const next = presets.find((option) => option.value === value)?.value;

        if (next) {
            setDraft((current) => ({
                ...current,
                preset: next,
                crop: withPreset(current.crop, next, image),
            }));
        }
    };

    const chooseMask = (value: string) => {
        if (value === '') {
            return;
        }

        setDraft((current) => ({
            ...current,
            mask: value === 'none' ? null : { type: value as MaskType },
        }));
    };

    const outline = maskOutline(mask);

    return (
        <Dialog open={open} onOpenChange={(next) => !next && dismiss()}>
            <DialogContent
                data-slot="thumbnail-editor"
                className="max-h-[calc(100dvh-2rem)] grid-rows-[auto_minmax(0,1fr)_auto] overflow-hidden p-4 sm:max-w-5xl sm:p-6"
                // A press beside the window does not close it: a drag that
                // misses the box would throw her work away. Cancel closes
                // it; the cross and Escape ask first once she has changed
                // something.
                onInteractOutside={(event) => event.preventDefault()}
                onOpenAutoFocus={(event) => {
                    // The crop box first: the arrow keys work at once.
                    event.preventDefault();
                    design.current
                        ?.querySelector<HTMLElement>(
                            '[data-slot="thumbnail-crop"]',
                        )
                        ?.focus();
                }}
            >
                <DialogHeader>
                    <DialogTitle>Edit thumbnail</DialogTitle>
                    <DialogDescription className="text-base">
                        Choose the part of this photo that stands for the piece
                        in the gallery and on the home page. The photo itself is
                        not changed.
                    </DialogDescription>
                </DialogHeader>

                <div
                    data-slot="thumbnail-editor-body"
                    className="-mx-1 grid content-start gap-5 overflow-y-auto px-1 pb-1"
                >
                    <div className="grid gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                        <section
                            aria-labelledby={`${id}-design`}
                            className="grid content-start gap-3"
                        >
                            <h3
                                id={`${id}-design`}
                                className="text-base font-semibold"
                            >
                                The photo
                            </h3>
                            {/* Room round the photo for the handles on its edges. */}
                            <div className="rounded-lg bg-muted p-4">
                                <div
                                    ref={design}
                                    data-slot="thumbnail-design"
                                    data-crop={`${crop.x},${crop.y},${crop.width},${crop.height}`}
                                    className="relative mx-auto touch-none select-none"
                                    style={{
                                        aspectRatio: `${photo.width} / ${photo.height}`,
                                        // As tall as the window leaves room
                                        // for between the heading and the
                                        // buttons, and never wider than its
                                        // pane: whole, in its own shape.
                                        width: `min(100%, calc(max(12rem, 100dvh - 21rem) * ${photo.width / photo.height}))`,
                                    }}
                                >
                                    <img
                                        src={photo.src}
                                        alt={photo.alt}
                                        draggable={false}
                                        className="absolute inset-0 size-full"
                                    />
                                    {/* What is left out, veiled: four strips round the box. */}
                                    <span
                                        aria-hidden="true"
                                        className="absolute inset-x-0 top-0 bg-background/70"
                                        style={{ height: percent(crop.y) }}
                                    />
                                    <span
                                        aria-hidden="true"
                                        className="absolute inset-x-0 bottom-0 bg-background/70"
                                        style={{
                                            height: percent(
                                                1 - crop.y - crop.height,
                                            ),
                                        }}
                                    />
                                    <span
                                        aria-hidden="true"
                                        className="absolute left-0 bg-background/70"
                                        style={{
                                            top: percent(crop.y),
                                            height: percent(crop.height),
                                            width: percent(crop.x),
                                        }}
                                    />
                                    <span
                                        aria-hidden="true"
                                        className="absolute right-0 bg-background/70"
                                        style={{
                                            top: percent(crop.y),
                                            height: percent(crop.height),
                                            width: percent(
                                                1 - crop.x - crop.width,
                                            ),
                                        }}
                                    />
                                    <div
                                        className="pointer-events-none absolute"
                                        style={{
                                            left: percent(crop.x),
                                            top: percent(crop.y),
                                            width: percent(crop.width),
                                            height: percent(crop.height),
                                        }}
                                    >
                                        <button
                                            type="button"
                                            data-slot="thumbnail-crop"
                                            aria-label="Crop box. Use the arrow keys to move it."
                                            aria-describedby={`${id}-keys`}
                                            className="pointer-events-auto absolute inset-0 cursor-move border-2 border-background outline-1 outline-foreground focus-visible:ring-[3px] focus-visible:ring-ring"
                                            onPointerDown={(event) =>
                                                begin(event, design.current)
                                            }
                                            onPointerMove={(event) => {
                                                const gone = travelled(event);

                                                if (gone) {
                                                    setCrop(
                                                        move(
                                                            gone.start,
                                                            gone.dx,
                                                            gone.dy,
                                                        ),
                                                    );
                                                }
                                            }}
                                            onPointerUp={end}
                                            onPointerCancel={end}
                                            onKeyDown={(event) => {
                                                const by = arrow(event);

                                                if (by) {
                                                    event.preventDefault();
                                                    setCrop(
                                                        move(
                                                            crop,
                                                            by.dx,
                                                            by.dy,
                                                        ),
                                                    );
                                                }
                                            }}
                                        />
                                        {outline && (
                                            <span
                                                aria-hidden="true"
                                                data-slot="thumbnail-mask-outline"
                                                className="absolute inset-0 border-2 border-dashed border-background outline-1 outline-foreground"
                                                style={outline}
                                            />
                                        )}
                                        {handles.map((handle) => (
                                            <button
                                                key={handle}
                                                type="button"
                                                data-slot="thumbnail-handle"
                                                data-handle={handle}
                                                aria-label={`${handleNames[handle]}. Use the arrow keys to change the size.`}
                                                className={cn(
                                                    'group pointer-events-auto absolute grid size-8 -translate-1/2 place-items-center rounded-full outline-none',
                                                    handlePlaces[handle],
                                                )}
                                                onPointerDown={(event) =>
                                                    begin(event, design.current)
                                                }
                                                onPointerMove={(event) => {
                                                    const gone =
                                                        travelled(event);

                                                    if (gone) {
                                                        setCrop(
                                                            resize(
                                                                gone.start,
                                                                handle,
                                                                gone.dx,
                                                                gone.dy,
                                                                image,
                                                                ratioFor(
                                                                    gone.start,
                                                                    event.shiftKey,
                                                                ),
                                                            ),
                                                        );
                                                    }
                                                }}
                                                onPointerUp={end}
                                                onPointerCancel={end}
                                                onKeyDown={(event) => {
                                                    const by = arrow(event);

                                                    if (by) {
                                                        event.preventDefault();
                                                        setCrop(
                                                            resize(
                                                                crop,
                                                                handle,
                                                                by.dx,
                                                                by.dy,
                                                                image,
                                                                ratio,
                                                            ),
                                                        );
                                                    }
                                                }}
                                            >
                                                <span className="size-3.5 rounded-xs border-2 border-foreground bg-background group-focus-visible:ring-[3px] group-focus-visible:ring-ring" />
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            </div>
                            <p
                                id={`${id}-keys`}
                                className="text-base text-muted-foreground"
                            >
                                Drag the box to move it, or a corner or an edge
                                to change its size. In “Free”, hold Shift to
                                keep its shape. With the keyboard: press Tab to
                                reach the box or a corner, then use the arrow
                                keys (with Shift for bigger steps).
                            </p>
                        </section>

                        <section
                            aria-labelledby={`${id}-preview`}
                            className="grid content-start gap-4"
                        >
                            <h3
                                id={`${id}-preview`}
                                className="text-base font-semibold"
                            >
                                The thumbnail
                            </h3>
                            <div className="rounded-lg bg-muted p-3">
                                <PreviewPane
                                    photo={photo}
                                    crop={crop}
                                    mask={mask}
                                    image={image}
                                    onChange={setCrop}
                                />
                            </div>
                            <div className="grid gap-2">
                                <span
                                    id={`${id}-shape`}
                                    className="text-base font-semibold"
                                >
                                    Shape
                                </span>
                                <ToggleGroup
                                    type="single"
                                    variant="outline"
                                    value={preset}
                                    onValueChange={choosePreset}
                                    aria-labelledby={`${id}-shape`}
                                    className="flex-wrap justify-start gap-2 data-[variant=outline]:shadow-none"
                                >
                                    {presets.map((option) => (
                                        <ToggleGroupItem
                                            key={option.value}
                                            value={option.value}
                                            className={cn(
                                                TOUCH,
                                                'flex-none rounded-md! border-l! px-3',
                                            )}
                                        >
                                            {option.label}
                                        </ToggleGroupItem>
                                    ))}
                                </ToggleGroup>
                            </div>

                            <div className="grid gap-2">
                                <span
                                    id={`${id}-mask`}
                                    className="text-base font-semibold"
                                >
                                    Mask
                                </span>
                                <ToggleGroup
                                    type="single"
                                    variant="outline"
                                    value={mask?.type ?? 'none'}
                                    onValueChange={chooseMask}
                                    aria-labelledby={`${id}-mask`}
                                    className="flex-wrap justify-start gap-2 data-[variant=outline]:shadow-none"
                                >
                                    {maskOptions.map((option) => (
                                        <ToggleGroupItem
                                            key={option.value}
                                            value={option.value}
                                            className={cn(
                                                TOUCH,
                                                'flex-none rounded-md! border-l! px-3',
                                            )}
                                        >
                                            {option.label}
                                        </ToggleGroupItem>
                                    ))}
                                </ToggleGroup>
                            </div>

                            <p className="text-base text-muted-foreground">
                                You can also drag the picture here to move it
                                inside its frame.
                            </p>

                            <Collapsible open={exact} onOpenChange={setExact}>
                                <CollapsibleTrigger asChild>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        className={cn(
                                            TOUCH,
                                            '-ml-3 text-base font-semibold',
                                        )}
                                    >
                                        <ChevronDown
                                            aria-hidden="true"
                                            className={cn(
                                                'transition-transform duration-fast',
                                                exact && 'rotate-180',
                                            )}
                                        />
                                        Exact position and size
                                    </Button>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <fieldset className="mt-2 grid gap-2">
                                        <legend className="sr-only">
                                            Exact position and size
                                        </legend>
                                        <p className="text-base text-muted-foreground">
                                            In pixels of the photo, which is{' '}
                                            {photo.width} wide and{' '}
                                            {photo.height} tall.
                                        </p>
                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-2 xl:grid-cols-4">
                                            {(
                                                [
                                                    ['x', 'From the left'],
                                                    ['y', 'From the top'],
                                                    ['width', 'Width'],
                                                    ['height', 'Height'],
                                                ] as const
                                            ).map(([field, label]) => (
                                                <PixelField
                                                    key={field}
                                                    id={`thumbnail-crop-${field}`}
                                                    label={label}
                                                    value={pixels[field]}
                                                    max={
                                                        field === 'x' ||
                                                        field === 'width'
                                                            ? photo.width
                                                            : photo.height
                                                    }
                                                    onCommit={(value) =>
                                                        setCrop(
                                                            withPixel(
                                                                crop,
                                                                field,
                                                                value,
                                                                image,
                                                                ratio,
                                                            ),
                                                        )
                                                    }
                                                />
                                            ))}
                                        </div>
                                    </fieldset>
                                </CollapsibleContent>
                            </Collapsible>
                        </section>
                    </div>
                </div>

                {asking ? (
                    <DialogFooter
                        data-slot="thumbnail-discard-question"
                        className="flex-row flex-wrap items-center justify-end gap-3 border-t border-border pt-4"
                    >
                        <p
                            id={`${id}-discard`}
                            role="alert"
                            className="mr-auto text-base font-medium"
                        >
                            Discard your changes to the thumbnail?
                        </p>
                        <Button
                            ref={keep}
                            type="button"
                            variant="outline"
                            className={TOUCH}
                            aria-describedby={`${id}-discard`}
                            onClick={keepEditing}
                        >
                            Keep editing
                        </Button>
                        <Button
                            type="button"
                            className={TOUCH}
                            onClick={onCancel}
                        >
                            Discard changes
                        </Button>
                    </DialogFooter>
                ) : (
                    <DialogFooter
                        data-slot="thumbnail-editor-actions"
                        className="flex-row flex-wrap justify-end gap-3 border-t border-border pt-4"
                    >
                        <Button
                            type="button"
                            variant="ghost"
                            className={cn(TOUCH, 'mr-auto')}
                            disabled={!changed}
                            onClick={() => setDraft(initial)}
                        >
                            <RotateCcw aria-hidden="true" />
                            Reset
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            className={TOUCH}
                            onClick={onCancel}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            className={TOUCH}
                            onClick={() => onUse(draft)}
                        >
                            Use this thumbnail
                        </Button>
                    </DialogFooter>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * The thumbnail the crop makes: the same photograph, placed so that only
 * the crop shows in a frame of the crop's own shape, through the mask.
 * Dragging the picture (or the arrow keys) moves the crop the other way on
 * the photograph: it is the same crop the box in the other pane draws.
 */
function PreviewPane({
    photo,
    crop,
    mask,
    image,
    onChange,
}: {
    photo: { src: string };
    crop: Crop;
    mask: ThumbnailMask | null;
    image: Size;
    onChange: (crop: Crop) => void;
}) {
    const drag = useRef<{
        pointer: number;
        x: number;
        y: number;
        crop: Crop;
        width: number;
        height: number;
    } | null>(null);
    const ratio = cropRatio(crop, image);

    const end = (event: PointerEvent<HTMLElement>) => {
        if (drag.current?.pointer === event.pointerId) {
            drag.current = null;
        }
    };

    return (
        <button
            type="button"
            data-slot="thumbnail-preview"
            aria-label="The thumbnail. Drag the picture, or use the arrow keys, to move it inside its frame."
            className="relative mx-auto block cursor-grab touch-none overflow-hidden outline-none select-none focus-visible:ring-[3px] focus-visible:ring-ring active:cursor-grabbing"
            style={{
                aspectRatio: String(ratio),
                // No taller than leaves Shape and Mask in view under it.
                width: `min(100%, 20rem, calc(max(7rem, min(40dvh, 100dvh - 35rem)) * ${ratio}))`,
                ...maskStyle(mask),
            }}
            onPointerDown={(event) => {
                if (
                    !event.isPrimary ||
                    (event.pointerType === 'mouse' && event.button !== 0)
                ) {
                    return;
                }

                const box = event.currentTarget.getBoundingClientRect();

                if (box.width === 0 || box.height === 0) {
                    return;
                }

                event.preventDefault();
                event.currentTarget.focus();
                event.currentTarget.setPointerCapture(event.pointerId);
                drag.current = {
                    pointer: event.pointerId,
                    x: event.clientX,
                    y: event.clientY,
                    crop,
                    width: box.width,
                    height: box.height,
                };
            }}
            onPointerMove={(event) => {
                const start = drag.current;

                if (!start || start.pointer !== event.pointerId) {
                    return;
                }

                // The frame shows `crop.width` of the photograph across its
                // own width: the picture going right is the crop going left.
                onChange(
                    move(
                        start.crop,
                        (-(event.clientX - start.x) / start.width) *
                            start.crop.width,
                        (-(event.clientY - start.y) / start.height) *
                            start.crop.height,
                    ),
                );
            }}
            onPointerUp={end}
            onPointerCancel={end}
            onKeyDown={(event) => {
                const by = arrow(event);

                if (by) {
                    event.preventDefault();
                    onChange(move(crop, -by.dx, -by.dy));
                }
            }}
        >
            <img
                src={photo.src}
                alt=""
                draggable={false}
                className="pointer-events-none absolute max-w-none"
                style={{
                    width: percent(1 / crop.width),
                    height: percent(1 / crop.height),
                    left: percent(-crop.x / crop.width),
                    top: percent(-crop.y / crop.height),
                }}
            />
        </button>
    );
}

/**
 * One whole number of pixels. While she types, what she typed stays as she
 * typed it; each number that can be read moves the crop at once, and
 * leaving the field shows what the crop really became.
 */
function PixelField({
    id,
    label,
    value,
    max,
    onCommit,
}: {
    id: string;
    label: string;
    value: number;
    max: number;
    onCommit: (value: number) => void;
}) {
    const [typed, setTyped] = useState<string | null>(null);

    return (
        <div className="grid gap-1">
            <Label htmlFor={id} className="text-base">
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                inputMode="numeric"
                min={0}
                max={max}
                step={1}
                value={typed ?? String(value)}
                className="h-11 text-base"
                onChange={(event) => {
                    const text = event.target.value;
                    const number = Number(text);
                    setTyped(text);

                    if (text.trim() !== '' && Number.isFinite(number)) {
                        onCommit(Math.round(number));
                    }
                }}
                onBlur={() => setTyped(null)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        setTyped(null);
                    }
                }}
            />
        </div>
    );
}
