import { ArrowDown, ArrowUp, CircleAlert, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Field } from '@/components/studio';
import { TOUCH } from '@/components/studio/artwork/photos-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SERIES_FIELD_IDS } from './types';
import type { SeriesLimits, StyleRow } from './types';
import type { SeriesEditor } from './use-series-editor';

function newRowKey(): string {
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

function sameName(a: string, b: string): boolean {
    return a.trim().toLowerCase() === b.trim().toLowerCase();
}

/**
 * The styles of a series (Pig, Sheep, Highland cow): added one at a time,
 * renamed in place, moved and removed. Which photographs show each style
 * is ticked on the photographs themselves. Saved with the rest of the
 * series.
 */
export function StylesField({
    editor,
    limits,
}: {
    editor: SeriesEditor;
    limits: SeriesLimits;
}) {
    const { values, saver } = editor;
    const styles = values.styles;
    const [name, setName] = useState('');
    const [nameError, setNameError] = useState<string | null>(null);
    const [announcement, setAnnouncement] = useState('');
    const direct = values.order_mode === 'direct';

    const update = (index: number, change: Partial<StyleRow>) =>
        editor.setStyles((rows) =>
            rows.map((row, at) => (at === index ? { ...row, ...change } : row)),
        );

    const move = (index: number, to: number) => {
        editor.setStyles((rows) => {
            if (to < 0 || to >= rows.length) {
                return rows;
            }

            const next = [...rows];
            const [moved] = next.splice(index, 1);
            next.splice(to, 0, moved);

            return next;
        });
        setAnnouncement(`Moved to position ${to + 1} of ${styles.length}.`);
    };

    const add = () => {
        const label = name.trim();

        if (label === '') {
            setNameError('Give the style a name, such as “Pig” or “Sheep”.');

            return;
        }

        if (styles.some((row) => sameName(row.label, label))) {
            setNameError(
                'There is already a style of this name. Give it a different one.',
            );

            return;
        }

        editor.setStyles((rows) => [
            ...rows,
            { id: null, key: newRowKey(), label, price: '', photos: [] },
        ]);
        setName('');
        setNameError(null);
        setAnnouncement(
            `“${label}” added. Tick the photos that show it, under each photo.`,
        );
    };

    const remove = (index: number) => {
        const gone = styles[index];
        editor.setStyles((rows) => rows.filter((_, at) => at !== index));
        setAnnouncement(`“${gone?.label ?? 'The style'}” removed.`);
    };

    return (
        <div
            id={SERIES_FIELD_IDS.styles}
            tabIndex={-1}
            data-field="styles"
            className="grid gap-6 outline-none"
        >
            {saver.errors.styles && (
                <p className="flex items-start gap-2 text-base font-medium text-destructive-foreground">
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{saver.errors.styles}</span>
                </p>
            )}

            {styles.length === 0 ? (
                <p className="text-base text-muted-foreground">
                    No styles yet. A series does not need any: without them, a
                    buyer simply orders a piece from the series.
                </p>
            ) : (
                <ol aria-label="Styles" className="grid gap-4">
                    {styles.map((style, index) => (
                        <li
                            key={style.id ?? style.key ?? index}
                            data-slot="style-row"
                            className="grid gap-4 rounded-xl border border-border p-5"
                        >
                            <div className="grid gap-4 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                                <Field
                                    id={`style-${index}-label`}
                                    label={`Style ${index + 1}`}
                                    error={
                                        saver.errors[`styles.${index}.label`]
                                    }
                                >
                                    <Input
                                        value={style.label}
                                        maxLength={limits.styleLabel}
                                        autoComplete="off"
                                        className="h-11"
                                        onChange={(event) =>
                                            update(index, {
                                                label: event.target.value,
                                            })
                                        }
                                    />
                                </Field>
                                <Field
                                    id={`style-${index}-price`}
                                    label="Adds to the price"
                                    hint={
                                        direct
                                            ? 'In dollars. Empty for the same price; -5 takes 5 off.'
                                            : 'In dollars. Not used while each piece is agreed with you first.'
                                    }
                                    error={
                                        saver.errors[`styles.${index}.price`]
                                    }
                                    optional
                                >
                                    <Input
                                        value={style.price}
                                        inputMode="text"
                                        autoComplete="off"
                                        className="h-11"
                                        onChange={(event) =>
                                            update(index, {
                                                price: event.target.value,
                                            })
                                        }
                                    />
                                </Field>
                            </div>
                            <p className="text-base text-muted-foreground">
                                {style.photos.filter((id) =>
                                    values.photos.some(
                                        (photo) => photo.id === id,
                                    ),
                                ).length === 0
                                    ? 'No photo shows this style yet. Tick it under a photo, below.'
                                    : `Shown by ${
                                          style.photos.filter((id) =>
                                              values.photos.some(
                                                  (photo) => photo.id === id,
                                              ),
                                          ).length
                                      } of the photos.`}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    className={TOUCH}
                                    disabled={index === 0}
                                    aria-label={`Move up: ${style.label}`}
                                    onClick={() => move(index, index - 1)}
                                >
                                    <ArrowUp aria-hidden="true" />
                                    Move up
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className={TOUCH}
                                    disabled={index === styles.length - 1}
                                    aria-label={`Move down: ${style.label}`}
                                    onClick={() => move(index, index + 1)}
                                >
                                    <ArrowDown aria-hidden="true" />
                                    Move down
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    className={TOUCH}
                                    aria-label={`Remove the style ${style.label}`}
                                    onClick={() => remove(index)}
                                >
                                    <Trash2 aria-hidden="true" />
                                    Remove
                                </Button>
                            </div>
                        </li>
                    ))}
                </ol>
            )}

            {styles.length < limits.styles && (
                <div className="flex flex-wrap items-end gap-3">
                    <div className="min-w-0 flex-1 basis-64">
                        <Field
                            id="style-new-label"
                            label="A new style"
                            hint="Such as “Pig”, “Sheep” or “Highland cow”. Orders already placed keep the name they were placed with."
                            error={nameError ?? undefined}
                            optional
                        >
                            <Input
                                value={name}
                                maxLength={limits.styleLabel}
                                autoComplete="off"
                                className="h-11"
                                onChange={(event) => {
                                    setName(event.target.value);
                                    setNameError(null);
                                }}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                        add();
                                    }
                                }}
                            />
                        </Field>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        className={TOUCH}
                        onClick={add}
                    >
                        <Plus aria-hidden="true" />
                        Add the style
                    </Button>
                </div>
            )}

            <p aria-live="polite" className="sr-only">
                {announcement}
            </p>
        </div>
    );
}

/**
 * Under one photograph: which styles it shows. One photograph may show
 * several; nothing is stored twice.
 */
export function PhotoStyles({
    editor,
    photoId,
    photoNumber,
}: {
    editor: SeriesEditor;
    photoId: number;
    photoNumber: number;
}) {
    const styles = editor.values.styles;

    if (styles.length === 0) {
        return null;
    }

    return (
        <fieldset data-slot="photo-styles" className="grid gap-2">
            <legend className="mb-1 text-base leading-snug font-semibold">
                Which styles does photo {photoNumber} show?
            </legend>
            <p className="text-base text-muted-foreground">
                When a visitor chooses a style, its photos come first. Tick as
                many as fit.
            </p>
            <div className="flex flex-wrap gap-2">
                {styles.map((style, at) => (
                    <label
                        key={style.id ?? style.key ?? at}
                        className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:checked]:border-primary has-[:checked]:bg-accent has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring"
                    >
                        <input
                            type="checkbox"
                            checked={style.photos.includes(photoId)}
                            onChange={() =>
                                editor.toggleStylePhoto(at, photoId)
                            }
                            className="size-5 shrink-0 accent-primary"
                        />
                        <span>{style.label}</span>
                    </label>
                ))}
            </div>
        </fieldset>
    );
}
