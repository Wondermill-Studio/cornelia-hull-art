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
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { CollectionCoverField } from './collection-cover-field';
import type { Offering } from './offering';
import { chooseOffering, offeringOf } from './offering';
import { TEXTAREA_CLASS, TOUCH } from './photos-field';
import { PrintsField } from './prints-field';
import type { SectionId } from './sections';
import { FIELD_IDS, MORE_DETAILS } from './sections';
import { PhotosWithThumbnail } from './thumbnail-field';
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
    /** Opens Private note from outside, when a message leads into it. */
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
                <PhotosWithThumbnail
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
    value,
    checked,
    disabled = false,
    onChange,
    children,
}: {
    id?: string;
    type: 'radio' | 'checkbox';
    name: string;
    value?: string;
    checked: boolean;
    disabled?: boolean;
    onChange: () => void;
    children: ReactNode;
}) {
    return (
        <label
            className={cn(
                'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                checked && 'border-primary bg-accent',
                disabled && 'cursor-not-allowed text-muted-foreground',
            )}
        >
            <input
                id={id}
                type={type}
                name={name}
                value={value}
                checked={checked}
                disabled={disabled}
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
    placeholder,
    max,
    optional = true,
    required = false,
}: {
    editor: ArtworkEditor;
    field: 'title' | 'year' | 'medium' | 'support' | 'dimensions';
    label: string;
    hint?: string;
    /** An example, shown in the empty box and gone once she types. */
    placeholder?: string;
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
                    placeholder={placeholder}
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
    placeholder,
    aside,
    max,
    rows = 3,
}: {
    editor: ArtworkEditor;
    field: 'summary' | 'private_note';
    label: string;
    hint?: string;
    /** An example, shown in the empty box and gone once she types. */
    placeholder?: string;
    /** Something of the field's own beside its label (Field's `aside`). */
    aside?: ReactNode;
    max: number;
    rows?: number;
}) {
    return (
        <div data-field={field}>
            <Field
                id={FIELD_IDS[field]}
                label={label}
                hint={hint}
                aside={aside}
                error={editor.saver.errors[field]}
                optional
            >
                <textarea
                    name={field}
                    rows={rows}
                    value={editor.values[field]}
                    maxLength={max}
                    placeholder={placeholder}
                    className={TEXTAREA_CLASS}
                    onChange={(event) => set(editor, field, event.target.value)}
                />
            </Field>
        </div>
    );
}

/**
 * The tick beside "A sentence about it": the sentence is kept for the
 * home page, and left off the piece's own page (D-300). What it does is
 * said three ways, since a tooltip is seen only with a mouse or the
 * keyboard: in the tooltip, in words read with the tick, and in the line
 * under the label, which changes with it.
 */
function FeaturedOnly({ editor }: { editor: ArtworkEditor }) {
    const id = FIELD_IDS.summary_featured_only;
    const error = editor.saver.errors.summary_featured_only;

    return (
        <div data-field="summary_featured_only" className="grid gap-1">
            <Tooltip>
                <TooltipTrigger asChild>
                    <label
                        className={cn(
                            TOUCH,
                            '-my-2 inline-flex cursor-pointer items-center gap-2 rounded-md text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                        )}
                    >
                        <input
                            id={id}
                            type="checkbox"
                            checked={editor.values.summary_featured_only}
                            onChange={(event) =>
                                set(
                                    editor,
                                    'summary_featured_only',
                                    event.target.checked,
                                )
                            }
                            aria-describedby={
                                error ? `${id}-error ${id}-hint` : `${id}-hint`
                            }
                            className="size-5 shrink-0 accent-primary"
                        />
                        <span>Featured only</span>
                    </label>
                </TooltipTrigger>
                <TooltipContent side="top" align="end" className="text-sm">
                    {FEATURED_ONLY_HINT}
                </TooltipContent>
            </Tooltip>
            <span id={`${id}-hint`} className="sr-only">
                {FEATURED_ONLY_HINT}
            </span>
            <FieldError id={`${id}-error`} error={error} />
        </div>
    );
}

const FEATURED_ONLY_HINT =
    'Hide this from art listing and show only as featured text';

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
                hint="As visitors will see it. You can change it at any time."
                max={limits.title}
                required
            />

            <div
                data-slot="studio-field"
                data-field="is_featured"
                data-invalid={saver.errors.is_featured ? true : undefined}
                className={cn(
                    'grid gap-2',
                    saver.errors.is_featured &&
                        'border-l-4 border-destructive pl-4',
                )}
            >
                <label
                    className={cn(
                        'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                        values.is_featured && 'border-primary bg-accent',
                    )}
                >
                    <input
                        id={FIELD_IDS.is_featured}
                        type="checkbox"
                        checked={values.is_featured}
                        onChange={(event) =>
                            set(editor, 'is_featured', event.target.checked)
                        }
                        className="size-5 shrink-0 accent-primary"
                        aria-describedby={
                            saver.errors.is_featured
                                ? 'artwork-featured-error artwork-featured-hint'
                                : 'artwork-featured-hint'
                        }
                    />
                    <span className="font-semibold">
                        Featured on the home page
                    </span>
                </label>
                <div
                    id="artwork-featured-hint"
                    className="grid gap-1 text-base text-muted-foreground"
                >
                    <p>
                        Shows this piece in the Featured part of the home page
                        once it is on the site. The home page shows the first{' '}
                        {options.featured.limit} featured pieces, in the order
                        of your artwork list, or your newest pieces while none
                        is featured.
                    </p>
                    {options.featured.count > options.featured.limit && (
                        <p data-slot="featured-over-limit">
                            {options.featured.count} pieces on the site are
                            featured now, so the home page shows only the first{' '}
                            {options.featured.limit} of them.
                        </p>
                    )}
                </div>
                <FieldError
                    id="artwork-featured-error"
                    error={saver.errors.is_featured}
                />
                <CollectionCoverField editor={editor} />
            </div>

            <ChoiceGroup
                field="category_id"
                legend="Collection"
                hint="Which part of the gallery it belongs in."
                error={saver.errors.category_id}
            >
                {options.removedCategory &&
                    values.category_id === options.removedCategory.id && (
                        <p
                            data-slot="removed-collection"
                            className="text-base sm:col-span-2"
                        >
                            This piece is in “{options.removedCategory.name}”, a
                            collection you removed in Site settings. It stays
                            there until you choose another one here, and is back
                            in it if you bring that collection back.
                        </p>
                    )}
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
                hint={
                    values.summary_featured_only
                        ? 'Shown as the featured text only, not under the title.'
                        : 'Shown under the title and as the featured text.'
                }
                placeholder="e.g. A sleeping fox on a smooth beach stone."
                aside={<FeaturedOnly editor={editor} />}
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
    const hasMore = values.private_note.trim() !== '';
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
                    placeholder="e.g. 2024 or about 2010"
                    max={limits.year}
                />
                <TextField
                    editor={editor}
                    field="dimensions"
                    label="Size"
                    placeholder="e.g. 8 x 6 cm"
                    max={limits.detail}
                />
                <TextField
                    editor={editor}
                    field="medium"
                    label="Made with"
                    placeholder="e.g. Acrylic paint"
                    max={limits.detail}
                />
                <TextField
                    editor={editor}
                    field="support"
                    label="Painted on"
                    placeholder="e.g. Beach stone or canvas"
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
                        Private note
                        {hasMore && !open && (
                            <span className="text-muted-foreground">
                                {' '}
                                (filled in)
                            </span>
                        )}
                    </Button>
                </CollapsibleTrigger>
                <CollapsibleContent className="mt-4 grid gap-8" forceMount>
                    <TextArea
                        editor={editor}
                        field="private_note"
                        label="Private note"
                        hint="Only people who use the studio see this."
                        placeholder="e.g. Frame is chipped."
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
    const offering = offeringOf(values);
    const forSale = offering === 'for_sale';
    // While a buyer is paying, the shop holds the piece: it stays for sale.
    const held = saver.record.values.availability === 'on_hold';
    const available = values.availability === 'available';
    const [announcement, setAnnouncement] = useState('');

    const choose = (choice: Offering) => {
        if (choice === offering) {
            return;
        }

        const next = chooseOffering(values, choice);

        saver.setValues((current) => ({ ...current, ...next }));
        setAnnouncement(
            choice === 'for_sale'
                ? 'For sale. Whether it is still available, and its price, are shown below.'
                : 'Shown only. The price and availability are put away.',
        );
    };

    const priceField = (
        <div data-field="price" className="max-w-xs">
            <Field
                id={FIELD_IDS.price}
                label="Price in dollars"
                hint={
                    forSale
                        ? 'Needed when the piece is Available.'
                        : 'Not shown on the site while the piece is not for sale.'
                }
                error={saver.errors.price}
                optional={!(forSale && available)}
                required={forSale && available}
            >
                <Input
                    name="price"
                    value={values.price}
                    inputMode="decimal"
                    placeholder="e.g. 85"
                    autoComplete="off"
                    className="h-11"
                    onChange={(event) =>
                        set(editor, 'price', event.target.value)
                    }
                />
            </Field>
        </div>
    );

    return (
        <div className="grid gap-8">
            <ChoiceGroup
                field="sales_method"
                legend="Is the original for sale?"
                hint={
                    held
                        ? 'A buyer is paying for this piece right now, so it stays for sale until their payment has gone through or their time has run out.'
                        : 'This is about the piece itself. Prints of it are separate, further down.'
                }
                error={saver.errors.sales_method}
            >
                <Choice
                    id={FIELD_IDS.sales_method}
                    type="radio"
                    name="offering"
                    value="shown"
                    checked={!forSale}
                    disabled={held && forSale}
                    onChange={() => choose('shown')}
                >
                    Shown only / Not for sale
                </Choice>
                <Choice
                    type="radio"
                    name="offering"
                    value="for_sale"
                    checked={forSale}
                    onChange={() => choose('for_sale')}
                >
                    For sale
                </Choice>
            </ChoiceGroup>

            <p role="status" className="sr-only">
                {announcement}
            </p>

            {forSale ? (
                <div
                    data-slot="for-sale-details"
                    className="grid gap-8 border-l-4 border-border pl-4 sm:pl-6"
                >
                    {/*
                     * How it is sold. Today there is one way, a set price
                     * (sales_method "fixed_price"), so nothing is asked.
                     * When there is a second (an auction, D-178), its
                     * choice goes here, first under "For sale": a
                     * ChoiceGroup over `options.salesMethods` without
                     * "display_only", setting `sales_method`, with that
                     * way's own settings shown beneath it in place of the
                     * price.
                     */}

                    <ChoiceGroup
                        field="availability"
                        legend="Is it still available?"
                        error={saver.errors.availability}
                    >
                        {options.availability
                            .filter((choice) => choice.value !== 'not_for_sale')
                            .map((choice, index) => (
                                <Choice
                                    key={choice.value}
                                    id={
                                        index === 0
                                            ? FIELD_IDS.availability
                                            : undefined
                                    }
                                    type="radio"
                                    name="availability"
                                    value={choice.value}
                                    checked={
                                        values.availability === choice.value
                                    }
                                    onChange={() =>
                                        set(
                                            editor,
                                            'availability',
                                            choice.value,
                                        )
                                    }
                                >
                                    {choice.label}
                                </Choice>
                            ))}
                    </ChoiceGroup>

                    {priceField}
                </div>
            ) : (
                <>
                    {values.availability === 'sold' && (
                        <p
                            data-slot="sold-note"
                            className="max-w-2xl text-base text-muted-foreground"
                        >
                            Your records say this piece was sold. That is kept,
                            and is not shown on the site while the piece is
                            shown only.
                        </p>
                    )}
                    {/* A price she typed earlier that cannot be saved still
                        needs somewhere to be put right. */}
                    {saver.errors.price && priceField}
                </>
            )}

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

            <PrintsField editor={editor} limits={limits} />
        </div>
    );
}
