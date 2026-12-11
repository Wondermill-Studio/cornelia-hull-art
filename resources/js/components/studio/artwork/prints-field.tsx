import { ArrowDown, ArrowUp, CircleAlert, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Field } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cents, priceProblem } from '@/lib/price';
import { FIELD_IDS } from './sections';
import { TOUCH } from './photos-field';
import type { ArtworkLimits, PrintRow } from './types';
import type { ArtworkEditor } from './use-artwork-editor';

const NOT_A_PRICE = 'The price must be a number, such as 45.';
const NOT_A_NUMBER =
    'How many there are must be a whole number, such as 10, or left empty for no limit.';

/** A new row's own key until the server gives it a number (save-queue.ts). */
function newRowKey(): string {
    return `print-${Math.random().toString(36).slice(2)}${Date.now().toString(36)}`;
}

/**
 * A size as the database compares sizes: without case or accents, so
 * "Petite" and "Petité" are the same size (App\Rules\DistinctInColumn).
 */
function sameSize(a: string, b: string): boolean {
    const plain = (text: string) =>
        text.trim().normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

    return plain(a) === plain(b);
}

type Draft = { label: string; price: string; stock: string };

const EMPTY: Draft = { label: '', price: '', stock: '' };

/**
 * Prints of a piece (work package 8): each with its size, its price and,
 * if there are only so many, how many. A new print is filled in on its own
 * and added when complete, so a half-typed one is never saved; existing ones
 * are changed in place, moved and removed. Saved with the rest of the piece.
 */
export function PrintsField({
    editor,
    limits,
}: {
    editor: ArtworkEditor;
    limits: ArtworkLimits;
}) {
    const { values, saver } = editor;
    const prints = values.prints;
    const [adding, setAdding] = useState(false);
    const [draft, setDraft] = useState<Draft>(EMPTY);
    const [draftErrors, setDraftErrors] = useState<Partial<Draft>>({});
    const error = saver.errors.prints;
    const shop = editor.record.shop;
    const counted = (id: number | null | undefined) =>
        id ? shop?.prints.find((size) => size.id === id) : undefined;

    const update = (index: number, change: Partial<PrintRow>) =>
        editor.setPrints((rows) =>
            rows.map((row, at) => (at === index ? { ...row, ...change } : row)),
        );

    const move = (index: number, to: number) =>
        editor.setPrints((rows) => {
            if (to < 0 || to >= rows.length) {
                return rows;
            }

            const next = [...rows];
            const [moved] = next.splice(index, 1);
            next.splice(to, 0, moved);

            return next;
        });

    const add = () => {
        const errors: Partial<Draft> = {};
        const label = draft.label.trim();

        if (label === '') {
            errors.label =
                'Say what this print is, such as “A4” or “Small, 20 x 25 cm”.';
        } else if (prints.some((row) => sameSize(row.label, label))) {
            errors.label =
                'There is already a print of this size. Give it a different one.';
        }

        const priceError = priceProblem(draft.price, NOT_A_PRICE);

        if (draft.price.trim() === '') {
            errors.price = 'Give this print a price.';
        } else if (priceError) {
            errors.price = priceError;
        } else if (cents(draft.price) === 0) {
            errors.price = 'Give this print a price above 0.';
        }

        if (
            draft.stock.trim() !== '' &&
            !/^\d{1,5}$/.test(draft.stock.trim())
        ) {
            errors.stock = NOT_A_NUMBER;
        }

        setDraftErrors(errors);

        if (Object.keys(errors).length > 0) {
            return;
        }

        editor.setPrints((rows) => [
            ...rows,
            {
                id: null,
                key: newRowKey(),
                label,
                price: draft.price.trim(),
                stock: draft.stock.trim(),
            },
        ]);
        setDraft(EMPTY);
        setAdding(false);
    };

    return (
        <div
            id={FIELD_IDS.prints}
            tabIndex={-1}
            data-field="prints"
            className="grid gap-4 outline-none"
        >
            <div>
                <h3 className="text-lg font-semibold">Prints</h3>
                <p className="text-base text-muted-foreground">
                    {prints.length === 0
                        ? 'You don’t offer prints of this piece.'
                        : 'Prints of this piece that you offer, in the order they are listed. Leave “How many” empty when there is no limit.'}
                </p>
            </div>

            {error && (
                <p className="flex items-start gap-2 text-base font-medium text-destructive-foreground">
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{error}</span>
                </p>
            )}

            {prints.length > 0 && (
                <ol
                    aria-label="Prints"
                    className="grid gap-4"
                    data-slot="print-list"
                >
                    {prints.map((row, index) => {
                        const name = row.label.trim() || `Print ${index + 1}`;

                        return (
                            <li
                                key={row.key ?? row.id ?? `new-${index}`}
                                data-slot="print-row"
                                aria-label={name}
                                className="grid gap-4 rounded-xl border border-border bg-card p-4 text-card-foreground"
                            >
                                <div className="grid gap-4 md:grid-cols-3">
                                    <Field
                                        id={`print-${index}-label`}
                                        label="Size"
                                        error={
                                            saver.errors[
                                                `prints.${index}.label`
                                            ]
                                        }
                                    >
                                        <Input
                                            value={row.label}
                                            maxLength={limits.printLabel}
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
                                        id={`print-${index}-price`}
                                        label="Price in dollars"
                                        error={
                                            saver.errors[
                                                `prints.${index}.price`
                                            ]
                                        }
                                    >
                                        <Input
                                            value={row.price}
                                            inputMode="decimal"
                                            autoComplete="off"
                                            className="h-11"
                                            onChange={(event) =>
                                                update(index, {
                                                    price: event.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field
                                        id={`print-${index}-stock`}
                                        label="How many"
                                        hint="How many you put on sale in all, counting any already sold."
                                        error={
                                            saver.errors[
                                                `prints.${index}.stock`
                                            ]
                                        }
                                        optional
                                    >
                                        <Input
                                            value={row.stock}
                                            inputMode="numeric"
                                            autoComplete="off"
                                            className="h-11"
                                            onChange={(event) =>
                                                update(index, {
                                                    stock: event.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                </div>
                                {counted(row.id) && (
                                    <p
                                        data-test="print-counted"
                                        className="text-base text-muted-foreground"
                                    >
                                        In the shop so far:{' '}
                                        {counted(row.id)?.text}
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className={TOUCH}
                                        disabled={index === 0}
                                        aria-label={`Move up: ${name}`}
                                        onClick={() => move(index, index - 1)}
                                    >
                                        <ArrowUp aria-hidden="true" />
                                        Move up
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className={TOUCH}
                                        disabled={index === prints.length - 1}
                                        aria-label={`Move down: ${name}`}
                                        onClick={() => move(index, index + 1)}
                                    >
                                        <ArrowDown aria-hidden="true" />
                                        Move down
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className={TOUCH}
                                        aria-label={`Remove: ${name}`}
                                        onClick={() =>
                                            editor.setPrints((rows) =>
                                                rows.filter(
                                                    (_, at) => at !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 aria-hidden="true" />
                                        Remove
                                    </Button>
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}

            {shop && shop.retired.length > 0 && (
                <div data-test="prints-retired" className="grid gap-1">
                    <p className="text-base text-muted-foreground">
                        Sizes you took off sale that orders still name. They are
                        kept so those orders stay right, and are not offered any
                        more:
                    </p>
                    <ul className="list-disc pl-6 text-base text-muted-foreground">
                        {shop.retired.map((size) => (
                            <li key={size.id} className="wrap-anywhere">
                                {size.label}: {size.sold} sold, {size.held}{' '}
                                being paid for.
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {adding ? (
                <div
                    role="group"
                    aria-labelledby="print-new-heading"
                    className="grid gap-4 rounded-xl border-2 border-dashed border-border p-4"
                    data-slot="print-new"
                >
                    <p id="print-new-heading" className="text-lg font-semibold">
                        A new print
                    </p>
                    <div className="grid gap-4 md:grid-cols-3">
                        <Field
                            id="print-new-label"
                            label="Size"
                            hint="Such as A4, or Small, 20 x 25 cm."
                            error={draftErrors.label}
                        >
                            <Input
                                value={draft.label}
                                maxLength={limits.printLabel}
                                autoComplete="off"
                                className="h-11"
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        label: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            id="print-new-price"
                            label="Price in dollars"
                            hint="A number, such as 45."
                            error={draftErrors.price}
                        >
                            <Input
                                value={draft.price}
                                inputMode="decimal"
                                autoComplete="off"
                                className="h-11"
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        price: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            id="print-new-stock"
                            label="How many"
                            hint="How many you are putting on sale. Leave empty if there is no limit."
                            error={draftErrors.stock}
                            optional
                        >
                            <Input
                                value={draft.stock}
                                inputMode="numeric"
                                autoComplete="off"
                                className="h-11"
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        stock: event.target.value,
                                    })
                                }
                            />
                        </Field>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" className={TOUCH} onClick={add}>
                            <Plus aria-hidden="true" />
                            Add this print
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            className={TOUCH}
                            onClick={() => {
                                setAdding(false);
                                setDraft(EMPTY);
                                setDraftErrors({});
                            }}
                        >
                            Cancel
                        </Button>
                    </div>
                </div>
            ) : (
                prints.length < limits.prints && (
                    <Button
                        type="button"
                        variant="outline"
                        className={`${TOUCH} justify-self-start`}
                        onClick={() => {
                            setAdding(true);
                            window.requestAnimationFrame(() =>
                                document
                                    .getElementById('print-new-label')
                                    ?.focus(),
                            );
                        }}
                    >
                        <Plus aria-hidden="true" />
                        {prints.length === 0
                            ? 'Offer prints of this piece'
                            : 'Add another print'}
                    </Button>
                )
            )}
        </div>
    );
}
