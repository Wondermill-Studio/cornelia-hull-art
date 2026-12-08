import { Link } from '@inertiajs/react';
import { ChevronDown, CircleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { RICH_TEXT_PRESETS } from '@/components/rich-text/features';
import { LazyRichTextEditor } from '@/components/rich-text/lazy-rich-text-editor';
import type { RichTextFeature } from '@/components/rich-text/types';
import { Field } from '@/components/studio';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { PhotosField, TEXTAREA_CLASS, TOUCH } from './photos-field';
import { PrintsField } from './prints-field';
import type { SectionId } from './sections';
import { FIELD_IDS, MORE_DETAILS } from './sections';
import type { ArtworkLimits, ArtworkOptions, ArtworkValues } from './types';
import type { ArtworkEditor } from './use-artwork-editor';

/** A piece's description: words and links, no pictures (those are its photos). */
const DESCRIPTION_FEATURES: readonly RichTextFeature[] =
    RICH_TEXT_PRESETS.default.filter((feature) => feature !== 'image');

export type SectionFieldsProps = {
    section: SectionId;
    editor: ArtworkEditor;
    options: ArtworkOptions;
    limits: ArtworkLimits;
    /** Opens More details from outside, when a message leads into it. */
    moreOpen?: boolean;
    onMoreOpenChange?: (open: boolean) => void;
};

/**
 * The fields of one part of a piece. The edit form renders every part, the
 * wizard one part per step: the same components, state and messages.
 */
export function ArtworkSectionFields({
    section,
    editor,
    options,
    limits,
    moreOpen,
    onMoreOpenChange,
}: SectionFieldsProps) {
    switch (section) {
        case 'photos':
            return (
                <PhotosField
                    editor={editor}
                    limits={limits}
                    suggestions={options.labelSuggestions}
                />
            );
        case 'about':
            return (
                <AboutFields
                    editor={editor}
                    options={options}
                    limits={limits}
                />
            );
        case 'details':
            return (
                <DetailsFields
                    editor={editor}
                    limits={limits}
                    moreOpen={moreOpen}
                    onMoreOpenChange={onMoreOpenChange}
                />
            );
        case 'selling':
            return (
                <SellingFields
                    editor={editor}
                    options={options}
                    limits={limits}
                />
            );
    }
}

function set<K extends keyof ArtworkValues>(
    editor: ArtworkEditor,
    field: K,
    value: ArtworkValues[K],
) {
    editor.saver.set(field, value);
}

function FieldError({ id, error }: { id: string; error?: string }) {
    if (!error) {
        return null;
    }

    return (
        <p
            id={id}
            className="flex items-start gap-2 text-base font-medium text-destructive-foreground"
        >
            <CircleAlert
                aria-hidden="true"
                className="mt-0.5 size-5 shrink-0"
            />
            <span>{error}</span>
        </p>
    );
}

/** A group of choices (radios or checkboxes) laid out like a Field. */
function ChoiceGroup({
    field,
    legend,
    hint,
    error,
    children,
}: {
    field: keyof ArtworkValues;
    legend: string;
    hint?: string;
    error?: string;
    children: ReactNode;
}) {
    const id = FIELD_IDS[field];

    return (
        <fieldset
            data-slot="studio-field"
            data-field={field}
            data-invalid={error ? true : undefined}
            aria-describedby={
                [error ? `${id}-error` : null, hint ? `${id}-hint` : null]
                    .filter(Boolean)
                    .join(' ') || undefined
            }
            className={cn(
                'grid gap-2',
                error && 'border-l-4 border-destructive pl-4',
            )}
        >
            <legend className="mb-2 text-base leading-snug font-semibold">
                {legend}
            </legend>
            {hint && (
                <p
                    id={`${id}-hint`}
                    className="text-base text-muted-foreground"
                >
                    {hint}
                </p>
            )}
            <FieldError id={`${id}-error`} error={error} />
            <div className="grid gap-2 sm:grid-cols-2">{children}</div>
        </fieldset>
    );
}

function Choice({
    id,
    type,
    name,
    checked,
    onChange,
    children,
}: {
    id?: string;
    type: 'radio' | 'checkbox';
    name: string;
    checked: boolean;
    onChange: () => void;
    children: ReactNode;
}) {
    return (
        <label
            className={cn(
                'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                checked && 'border-primary bg-accent',
            )}
        >
            <input
                id={id}
                type={type}
                name={name}
                checked={checked}
                onChange={onChange}
                className="size-5 shrink-0 accent-primary"
            />
            <span>{children}</span>
        </label>
    );
}

function TextField({
    editor,
    field,
    label,
    hint,
    max,
    optional = true,
    required = false,
}: {
    editor: ArtworkEditor;
    field: 'title' | 'year' | 'medium' | 'support' | 'dimensions';
    label: string;
    hint?: string;
    max: number;
    optional?: boolean;
    required?: boolean;
}) {
    return (
        <div data-field={field}>
            <Field
                id={FIELD_IDS[field]}
                label={label}
                hint={hint}
                error={editor.saver.errors[field]}
                optional={optional && !required}
                required={required}
            >
                <Input
                    name={field}
                    value={editor.values[field]}
                    maxLength={max}
                    autoComplete="off"
                    className={cn('h-11', field === 'title' && 'h-12 text-lg')}
                    onChange={(event) => set(editor, field, event.target.value)}
                />
            </Field>
        </div>
    );
}

function TextArea({
    editor,
    field,
    label,
    hint,
    max,
    rows = 3,
}: {
    editor: ArtworkEditor;
    field: 'summary' | 'private_note';
    label: string;
    hint?: string;
    max: number;
    rows?: number;
}) {
    return (
        <div data-field={field}>
            <Field
                id={FIELD_IDS[field]}
                label={label}
                hint={hint}
                error={editor.saver.errors[field]}
                optional
            >
                <textarea
                    name={field}
                    rows={rows}
                    value={editor.values[field]}
                    maxLength={max}
                    className={TEXTAREA_CLASS}
                    onChange={(event) => set(editor, field, event.target.value)}
                />
            </Field>
        </div>
    );
}

function AboutFields({
    editor,
    options,
    limits,
}: {
    editor: ArtworkEditor;
    options: ArtworkOptions;
    limits: ArtworkLimits;
}) {
    const { values, saver } = editor;
    const subjectError =
        saver.errors.subjects ??
        Object.entries(saver.errors).find(([key]) =>
            key.startsWith('subjects.'),
        )?.[1];

    return (
        <div className="grid gap-8">
            <TextField
                editor={editor}
                field="title"
                label="Title"
                hint="As visitors will see it. You can change it until the piece goes on the site, and afterwards too."
                max={limits.title}
                required
            />

            <ChoiceGroup
                field="category_id"
                legend="Collection"
                hint="Which part of the gallery it belongs in."
                error={saver.errors.category_id}
            >
                {options.categories.map((category, index) => (
                    <Choice
                        key={category.id}
                        id={index === 0 ? FIELD_IDS.category_id : undefined}
                        type="radio"
                        name="category_id"
                        checked={values.category_id === category.id}
                        onChange={() => set(editor, 'category_id', category.id)}
                    >
                        {category.name}
                    </Choice>
                ))}
            </ChoiceGroup>

            {options.subjects.length > 0 && (
                <ChoiceGroup
                    field="subjects"
                    legend="Subjects"
                    hint="Tick any that fit. Visitors can look through the gallery by subject."
                    error={subjectError}
                >
                    {options.subjects.map((subject, index) => (
                        <Choice
                            key={subject.id}
                            id={index === 0 ? FIELD_IDS.subjects : undefined}
                            type="checkbox"
                            name="subjects"
                            checked={values.subjects.includes(subject.id)}
                            onChange={() =>
                                set(
                                    editor,
                                    'subjects',
                                    values.subjects.includes(subject.id)
                                        ? values.subjects.filter(
                                              (id) => id !== subject.id,
                                          )
                                        : [...values.subjects, subject.id].sort(
                                              (a, b) => a - b,
                                          ),
                                )
                            }
                        >
                            {subject.name}
                        </Choice>
                    ))}
                </ChoiceGroup>
            )}

            <TextArea
                editor={editor}
                field="summary"
                label="A sentence about it"
                hint="Shown under the title. For example: “A sleeping fox on a smooth beach stone.”"
                max={limits.summary}
                rows={2}
            />
        </div>
    );
}

function DetailsFields({
    editor,
    limits,
    moreOpen,
    onMoreOpenChange,
}: {
    editor: ArtworkEditor;
    limits: ArtworkLimits;
    moreOpen?: boolean;
    onMoreOpenChange?: (open: boolean) => void;
}) {
    const { values, saver } = editor;
    const [openHere, setOpenHere] = useState(false);
    const hasMore = values.private_note.trim() !== '' || values.is_featured;
    const errorInside = MORE_DETAILS.some((field) => saver.errors[field]);
    const open = (moreOpen ?? openHere) || errorInside;
    const descriptionId = FIELD_IDS.description;
    const descriptionError = saver.errors.description;

    return (
        <div className="grid gap-8">
            <div className="grid gap-8 md:grid-cols-2">
                <TextField
                    editor={editor}
                    field="year"
                    label="Year"
                    hint="Such as 2024, or “about 2010”."
                    max={limits.year}
                />
                <TextField
                    editor={editor}
                    field="dimensions"
                    label="Size"
                    hint="Such as 8 x 6 cm."
                    max={limits.detail}
                />
                <TextField
                    editor={editor}
                    field="medium"
                    label="Made with"
                    hint="Such as acrylic paint."
                    max={limits.detail}
                />
                <TextField
                    editor={editor}
                    field="support"
                    label="Painted on"
                    hint="Such as a beach stone, or canvas."
                    max={limits.detail}
                />
            </div>

            <div
                data-slot="studio-field"
                data-field="description"
                data-invalid={descriptionError ? true : undefined}
                className={cn(
                    'grid gap-2',
                    descriptionError && 'border-l-4 border-destructive pl-4',
                )}
            >
                <p
                    id={`${descriptionId}-label`}
                    className="text-base leading-snug font-semibold"
                >
                    Description{' '}
                    <span className="font-normal text-muted-foreground">
                        (optional)
                    </span>
                </p>
                <p
                    id={`${descriptionId}-hint`}
                    className="text-base text-muted-foreground"
                >
                    The story of the piece, as long as you like. Use the buttons
                    above the text for headings, bold, lists and links.
                </p>
                <FieldError
                    id={`${descriptionId}-error`}
                    error={descriptionError}
                />
                <LazyRichTextEditor
                    id={descriptionId}
                    value={values.description}
                    onChange={(html) => set(editor, 'description', html)}
                    features={DESCRIPTION_FEATURES}
                    maxLength={limits.description}
                    minHeight="10rem"
                    aria-labelledby={`${descriptionId}-label`}
                    aria-describedby={
                        descriptionError
                            ? `${descriptionId}-error ${descriptionId}-hint`
                            : `${descriptionId}-hint`
                    }
                    invalid={Boolean(descriptionError)}
                />
            </div>

            <Collapsible
                open={open}
                onOpenChange={(value) => {
                    setOpenHere(value);
                    onMoreOpenChange?.(value);
                }}
            >
                <CollapsibleTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        className={cn(TOUCH, '-ml-3 gap-2')}
                    >
                        <ChevronDown
                            aria-hidden="true"
                            className={cn(
                                'size-5 transition-transform',
                                open && 'rotate-180',
                            )}
                        />
                        More details
                        {hasMore && !open && (
                            <span className="text-muted-foreground">
                                {' '}
                                (filled in)
                            </span>
                        )}
                    </Button>
                </CollapsibleTrigger>
                <CollapsibleContent className="mt-4 grid gap-8" forceMount>
                    <div data-field="is_featured" className="grid gap-2">
                        <label className="flex min-h-12 cursor-pointer items-start gap-3 text-base">
                            <input
                                id={FIELD_IDS.is_featured}
                                type="checkbox"
                                checked={values.is_featured}
                                onChange={(event) =>
                                    set(
                                        editor,
                                        'is_featured',
                                        event.target.checked,
                                    )
                                }
                                className="mt-1 size-5 shrink-0 accent-primary"
                                aria-describedby="artwork-featured-hint"
                            />
                            <span>
                                <span className="font-semibold">
                                    Feature this piece
                                </span>
                                <span
                                    id="artwork-featured-hint"
                                    className="block text-muted-foreground"
                                >
                                    Featured pieces are picked out on the site,
                                    for example on the home page.
                                </span>
                            </span>
                        </label>
                        <FieldError
                            id="artwork-featured-error"
                            error={saver.errors.is_featured}
                        />
                    </div>

                    <TextArea
                        editor={editor}
                        field="private_note"
                        label="Private note"
                        hint="Only people who use the studio see this. For example: “Frame is chipped.”"
                        max={limits.privateNote}
                    />
                </CollapsibleContent>
            </Collapsible>
        </div>
    );
}

function SellingFields({
    editor,
    options,
    limits,
}: {
    editor: ArtworkEditor;
    options: ArtworkOptions;
    limits: ArtworkLimits;
}) {
    const { values, saver } = editor;

    return (
        <div className="grid gap-8">
            <ChoiceGroup
                field="sales_method"
                legend="How is it offered?"
                hint="“Shown only” puts the piece on your site without a price and without a way to buy it, whatever you choose below."
                error={saver.errors.sales_method}
            >
                {options.salesMethods.map((choice, index) => (
                    <Choice
                        key={choice.value}
                        id={index === 0 ? FIELD_IDS.sales_method : undefined}
                        type="radio"
                        name="sales_method"
                        checked={values.sales_method === choice.value}
                        onChange={() =>
                            set(editor, 'sales_method', choice.value)
                        }
                    >
                        {choice.label}
                    </Choice>
                ))}
            </ChoiceGroup>

            <ChoiceGroup
                field="availability"
                legend="For sale?"
                error={saver.errors.availability}
            >
                {options.availability.map((choice, index) => (
                    <Choice
                        key={choice.value}
                        id={index === 0 ? FIELD_IDS.availability : undefined}
                        type="radio"
                        name="availability"
                        checked={values.availability === choice.value}
                        onChange={() =>
                            set(editor, 'availability', choice.value)
                        }
                    >
                        {choice.label}
                    </Choice>
                ))}
            </ChoiceGroup>

            {editor.record.shop?.original && (
                <p
                    data-test="piece-in-shop"
                    data-state={editor.record.shop.original.state}
                    className="max-w-2xl rounded-xl border border-border bg-card p-4 text-base text-card-foreground"
                >
                    {editor.record.shop.original.text}
                    {editor.record.shop.original.order && (
                        <>
                            {' '}
                            <Link
                                href={editor.record.shop.original.order.url}
                                className="rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                            >
                                See order{' '}
                                {editor.record.shop.original.order.number}
                            </Link>
                        </>
                    )}
                </p>
            )}

            <div data-field="price" className="max-w-xs">
                <Field
                    id={FIELD_IDS.price}
                    label="Price"
                    hint={
                        values.sales_method === 'fixed_price'
                            ? 'In dollars, without the $ sign. Needed when the piece is Available.'
                            : 'In dollars, without the $ sign. Not shown on your site while the piece is shown only.'
                    }
                    error={saver.errors.price}
                    optional={
                        values.availability !== 'available' ||
                        values.sales_method !== 'fixed_price'
                    }
                    required={
                        values.availability === 'available' &&
                        values.sales_method === 'fixed_price'
                    }
                >
                    <Input
                        name="price"
                        value={values.price}
                        inputMode="decimal"
                        autoComplete="off"
                        className="h-11"
                        onChange={(event) =>
                            set(editor, 'price', event.target.value)
                        }
                    />
                </Field>
            </div>

            <PrintsField editor={editor} limits={limits} />
        </div>
    );
}
