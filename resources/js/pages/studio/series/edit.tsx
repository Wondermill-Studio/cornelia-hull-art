import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, CircleAlert, EyeOff, Globe, Trash2 } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { RICH_TEXT_PRESETS } from '@/components/rich-text/features';
import { LazyRichTextEditor } from '@/components/rich-text/lazy-rich-text-editor';
import type { RichTextFeature } from '@/components/rich-text/types';
import {
    ActionBar,
    ConfirmDialog,
    Field,
    PageHeader,
    SaveState,
    StatusLabel,
} from '@/components/studio';
import type { StudioStatus } from '@/components/studio';
import {
    PhotosField,
    TEXTAREA_CLASS,
    TOUCH,
} from '@/components/studio/artwork/photos-field';
import { MissingList } from '@/components/studio/artwork/review';
import {
    RecordSaverDialogs,
    SaveProblemNotice,
} from '@/components/studio/record-saver-dialogs';
import {
    PhotoStyles,
    StylesField,
} from '@/components/studio/series/styles-field';
import { SERIES_FIELD_IDS } from '@/components/studio/series/types';
import type {
    SeriesField,
    SeriesLimits,
    SeriesMissing,
    SeriesOptions,
    SeriesProps,
} from '@/components/studio/series/types';
import { useSeriesEditor } from '@/components/studio/series/use-series-editor';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';
import { index } from '@/routes/studio/series';

type Props = {
    series: SeriesProps;
    options: SeriesOptions;
    limits: SeriesLimits;
    /** Its page on the site, while it is there. */
    publicHref: string | null;
};

/** A series' description: words and links, no pictures (those are its photos). */
const DESCRIPTION_FEATURES: readonly RichTextFeature[] =
    RICH_TEXT_PRESETS.default.filter((feature) => feature !== 'image');

/** Moves the focus to a control. */
function goTo(targetId: string): void {
    window.requestAnimationFrame(() => {
        const element = document.getElementById(targetId);
        element?.focus({ preventScroll: true });
        element?.scrollIntoView({ block: 'center' });
    });
}

/** The server's messages as links to the control each is about. */
function errorLinks(
    errors: Record<string, string>,
    photos: { id: number }[],
): SeriesMissing[] {
    return Object.entries(errors).map(([key, text]) => {
        const parts = key.split('.');
        const field = parts[0] as SeriesField;
        let targetId = SERIES_FIELD_IDS[field] ?? SERIES_FIELD_IDS.title;

        if (field === 'photos' && parts.length >= 3) {
            const item = photos[Number(parts[1])];

            if (item) {
                targetId =
                    parts[2] === 'label'
                        ? `photo-${item.id}-label`
                        : `photo-${item.id}-alt`;
            }
        }

        if (field === 'styles' && parts.length >= 3) {
            targetId = `style-${parts[1]}-${parts[2] === 'price' ? 'price' : 'label'}`;
        }

        return { key, text, targetId };
    });
}

function Section({
    id,
    title,
    description,
    children,
}: {
    id: string;
    title: string;
    description: string;
    children: ReactNode;
}) {
    return (
        <section
            id={`section-${id}`}
            aria-labelledby={`section-${id}-title`}
            data-section={id}
            className="grid gap-6"
        >
            <div className="border-b border-border pb-3">
                <h2
                    id={`section-${id}-title`}
                    className="text-2xl font-semibold"
                >
                    {title}
                </h2>
                <p className="mt-1 text-base text-muted-foreground">
                    {description}
                </p>
            </div>
            {children}
        </section>
    );
}

/**
 * Editing one made-to-order series: what it is, its styles, its
 * photographs (each ticked for the styles it shows) and how a piece from
 * it is bought. Built as a piece's editor is, on the same parts.
 *
 * A draft (or a hidden series) saves itself as she works. A series on the
 * site keeps her changes here, photographs included, until she presses
 * Save changes.
 */
export default function EditSeries({
    series,
    options,
    limits,
    publicHref,
}: Props) {
    const editor = useSeriesEditor(series);
    const { saver, onSite, record, values } = editor;
    const [confirming, setConfirming] = useState<
        'take-off' | 'hide' | 'trash' | null
    >(null);
    const alertRef = useRef<HTMLElement & HTMLDivElement>(null);
    const status = record.status as StudioStatus;
    const direct = values.order_mode === 'direct';
    const descriptionError = saver.errors.description;
    const descriptionId = SERIES_FIELD_IDS.description;

    useEffect(() => {
        if (editor.message) {
            alertRef.current?.focus({ preventScroll: true });
            alertRef.current?.scrollIntoView({ block: 'center' });
        }
    }, [editor.message]);

    const links = errorLinks(saver.errors, values.photos);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        editor.setMessage(null);

        if (onSite) {
            void saver.save().then((saved) => {
                if (saved) {
                    toast.success('Your changes are saved, and on the site.');
                } else {
                    editor.setMessage(
                        'Your changes are not saved yet, so the site has not changed.',
                    );
                }
            });
        } else {
            void saver.flush();
        }
    };

    return (
        <>
            <Head title={editor.title} />

            <Link
                href={index()}
                className="mb-6 inline-flex min-h-11 items-center gap-2 rounded-sm text-base font-medium text-muted-foreground underline-offset-4 outline-none hover:text-foreground hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <ArrowLeft aria-hidden="true" className="size-5" />
                All series
            </Link>

            <PageHeader
                title={editor.title}
                description={
                    onSite
                        ? 'This series is on the site. Your changes, photos included, stay here until you press Save changes.'
                        : status === 'archived'
                          ? 'This series is hidden: kept here, not on the site. Your changes save themselves.'
                          : 'This series is a draft, not on the site. Your changes save themselves as you work.'
                }
                action={
                    <StatusLabel
                        status={status}
                        label={
                            typeof record.status_label === 'string'
                                ? record.status_label
                                : status
                        }
                    />
                }
            />

            {record.slug && (
                <p
                    data-test="series-address"
                    className="mb-8 max-w-3xl text-base text-muted-foreground"
                >
                    Its address on the site is{' '}
                    <span className="font-medium break-all text-foreground">
                        /made-to-order/{record.slug}
                    </span>
                    . It stays the same when you change the title, so links to
                    it keep working.{' '}
                    {publicHref && onSite && (
                        <a
                            href={publicHref}
                            className="rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                        >
                            See it on the site
                        </a>
                    )}
                </p>
            )}

            <SaveProblemNotice saver={saver} />

            <form
                onSubmit={submit}
                noValidate
                className="max-w-3xl"
                data-slot="series-form"
            >
                <div className="grid gap-14">
                    <Section
                        id="about"
                        title="About the series"
                        description="What visitors read about it."
                    >
                        <div className="grid gap-8">
                            <div data-field="title">
                                <Field
                                    id={SERIES_FIELD_IDS.title}
                                    label="Title"
                                    hint="As visitors will see it, such as “Felted farm animals”."
                                    error={saver.errors.title}
                                    required
                                >
                                    <Input
                                        name="title"
                                        value={values.title}
                                        maxLength={limits.title}
                                        autoComplete="off"
                                        className="h-12 text-lg"
                                        onChange={(event) =>
                                            saver.set(
                                                'title',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </Field>
                            </div>

                            <div data-field="summary">
                                <Field
                                    id={SERIES_FIELD_IDS.summary}
                                    label="A sentence about it"
                                    hint="Shown under the title, and in the list of what you make to order."
                                    error={saver.errors.summary}
                                    optional
                                >
                                    <textarea
                                        name="summary"
                                        rows={2}
                                        value={values.summary}
                                        maxLength={limits.summary}
                                        className={TEXTAREA_CLASS}
                                        onChange={(event) =>
                                            saver.set(
                                                'summary',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </Field>
                            </div>

                            <div
                                data-slot="studio-field"
                                data-field="description"
                                data-invalid={
                                    descriptionError ? true : undefined
                                }
                                className={cn(
                                    'grid gap-2',
                                    descriptionError &&
                                        'border-l-4 border-destructive pl-4',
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
                                    What the pieces are, how you make them, what
                                    a buyer can ask for. Use the buttons above
                                    the text for headings, bold, lists and
                                    links.
                                </p>
                                {descriptionError && (
                                    <p
                                        id={`${descriptionId}-error`}
                                        className="flex items-start gap-2 text-base font-medium text-destructive-foreground"
                                    >
                                        <CircleAlert
                                            aria-hidden="true"
                                            className="mt-0.5 size-5 shrink-0"
                                        />
                                        <span>{descriptionError}</span>
                                    </p>
                                )}
                                <LazyRichTextEditor
                                    id={descriptionId}
                                    value={values.description}
                                    onChange={(html) =>
                                        saver.set('description', html)
                                    }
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
                        </div>
                    </Section>

                    <Section
                        id="styles"
                        title="Styles"
                        description="The kinds a buyer chooses between, in the order they are offered."
                    >
                        <StylesField editor={editor} limits={limits} />
                    </Section>

                    <Section
                        id="photos"
                        title="Photos"
                        description="The first photo is the cover. Under each photo, tick the styles it shows."
                    >
                        <PhotosField
                            editor={editor}
                            limits={limits}
                            suggestions={options.labelSuggestions}
                            noun="series"
                            altExample="A felted pig, pink, about the size of a hand, standing on a wooden table."
                            extra={(item, at) => (
                                <PhotoStyles
                                    editor={editor}
                                    photoId={item.id}
                                    photoNumber={at + 1}
                                />
                            )}
                        />
                    </Section>

                    <Section
                        id="buying"
                        title="Buying"
                        description="How a piece from this series is bought, what it costs and what a buyer may tell you."
                    >
                        <div className="grid gap-8">
                            <fieldset
                                data-slot="studio-field"
                                data-field="order_mode"
                                data-invalid={
                                    saver.errors.order_mode ? true : undefined
                                }
                                className="grid gap-2"
                            >
                                <legend className="mb-2 text-base leading-snug font-semibold">
                                    How is a piece from this series bought?
                                </legend>
                                <p className="text-base text-muted-foreground">
                                    “Bought directly” lets a visitor pay at once
                                    at the price below. “Approved by you first”
                                    shows the series with a way to ask you for
                                    one; nothing is paid until you have agreed.
                                </p>
                                {saver.errors.order_mode && (
                                    <p className="text-base font-medium text-destructive-foreground">
                                        {saver.errors.order_mode}
                                    </p>
                                )}
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {options.orderModes.map((choice, at) => (
                                        <label
                                            key={choice.value}
                                            className={cn(
                                                'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                                                values.order_mode ===
                                                    choice.value &&
                                                    'border-primary bg-accent',
                                            )}
                                        >
                                            <input
                                                id={
                                                    at === 0
                                                        ? SERIES_FIELD_IDS.order_mode
                                                        : undefined
                                                }
                                                type="radio"
                                                name="order_mode"
                                                checked={
                                                    values.order_mode ===
                                                    choice.value
                                                }
                                                onChange={() =>
                                                    saver.set(
                                                        'order_mode',
                                                        choice.value,
                                                    )
                                                }
                                                className="size-5 shrink-0 accent-primary"
                                            />
                                            <span>{choice.label}</span>
                                        </label>
                                    ))}
                                </div>
                            </fieldset>

                            <div data-field="price" className="max-w-xs">
                                <Field
                                    id={SERIES_FIELD_IDS.price}
                                    label="Price of one"
                                    hint={
                                        direct
                                            ? 'In dollars, without the $ sign. A style may add to it or take off it.'
                                            : 'In dollars, without the $ sign. Shown as “From” this price; leave it empty to show none.'
                                    }
                                    error={saver.errors.price}
                                    optional={!direct}
                                    required={direct}
                                >
                                    <Input
                                        name="price"
                                        value={values.price}
                                        inputMode="decimal"
                                        autoComplete="off"
                                        className="h-11"
                                        onChange={(event) =>
                                            saver.set(
                                                'price',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </Field>
                            </div>

                            <div data-field="lead_time">
                                <Field
                                    id={SERIES_FIELD_IDS.lead_time}
                                    label="How long making one takes"
                                    hint="In your own words, such as “About three weeks”. Shown on the series’ page, and kept on each order."
                                    error={saver.errors.lead_time}
                                    optional
                                >
                                    <Input
                                        name="lead_time"
                                        value={values.lead_time}
                                        maxLength={limits.leadTime}
                                        autoComplete="off"
                                        className="h-11"
                                        onChange={(event) =>
                                            saver.set(
                                                'lead_time',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </Field>
                            </div>

                            <div
                                data-field="accepts_notes"
                                className="grid gap-2"
                            >
                                <label className="flex min-h-12 cursor-pointer items-center gap-3 text-base">
                                    <input
                                        id={SERIES_FIELD_IDS.accepts_notes}
                                        type="checkbox"
                                        name="accepts_notes"
                                        checked={values.accepts_notes}
                                        onChange={(event) =>
                                            saver.set(
                                                'accepts_notes',
                                                event.target.checked,
                                            )
                                        }
                                        className="size-5 shrink-0 accent-primary"
                                    />
                                    <span className="font-semibold">
                                        A buyer may write a note with their
                                        order
                                    </span>
                                </label>
                                <p className="text-base text-muted-foreground">
                                    Up to {limits.customerNote} characters of
                                    plain words, such as a colour they would
                                    like. You see the note on the order. A note
                                    is only a request: you may still decline
                                    what you will not make.
                                </p>
                                {saver.errors.accepts_notes && (
                                    <p className="text-base font-medium text-destructive-foreground">
                                        {saver.errors.accepts_notes}
                                    </p>
                                )}
                            </div>

                            {values.accepts_notes && (
                                <div data-field="note_prompt">
                                    <Field
                                        id={SERIES_FIELD_IDS.note_prompt}
                                        label="The words above the note"
                                        hint={`Leave it empty to ask “${options.defaultNotePrompt}”`}
                                        error={saver.errors.note_prompt}
                                        optional
                                    >
                                        <Input
                                            name="note_prompt"
                                            value={values.note_prompt}
                                            maxLength={limits.notePrompt}
                                            autoComplete="off"
                                            className="h-11"
                                            onChange={(event) =>
                                                saver.set(
                                                    'note_prompt',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </Field>
                                </div>
                            )}
                        </div>
                    </Section>

                    {/* A refused "Put on the site" is answered in this
                        one box, not in a second list under it. */}
                    {!onSite && (
                        <MissingList
                            missing={editor.missing}
                            onGo={(item) => goTo(item.targetId)}
                            headingLevel={2}
                            refused={editor.publishRefusal}
                            also={links}
                            alertRef={alertRef}
                        />
                    )}
                </div>

                {editor.message && editor.publishRefusal === null && (
                    <div
                        ref={alertRef}
                        role="alert"
                        tabIndex={-1}
                        data-slot="series-message"
                        className="mt-8 space-y-3 rounded-sm border-l-4 border-destructive pl-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <p className="text-base font-medium text-destructive-foreground">
                            {editor.message}
                        </p>
                        {links.length > 0 && (
                            <ul className="list-disc space-y-1 pl-6 text-base">
                                {links.map((item) => (
                                    <li key={item.key}>
                                        <a
                                            href={`#${item.targetId}`}
                                            onClick={(event) => {
                                                event.preventDefault();
                                                goTo(item.targetId);
                                            }}
                                            className="rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                                        >
                                            {item.text}
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                )}

                <ActionBar
                    status={
                        <SaveState
                            status={saver.status}
                            detail={saver.detail}
                            onRetry={
                                saver.canRetry ? saver.retryNow : undefined
                            }
                        />
                    }
                >
                    {onSite ? (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className={TOUCH}
                                disabled={!saver.canDiscard || editor.working}
                                onClick={() => void editor.discardChanges()}
                            >
                                Discard changes
                            </Button>
                            <Button
                                type="submit"
                                size="lg"
                                className={TOUCH}
                                disabled={!saver.dirty || saver.busy}
                            >
                                Save changes
                            </Button>
                        </>
                    ) : (
                        <Button
                            type="button"
                            size="lg"
                            className={TOUCH}
                            disabled={editor.working}
                            onClick={() => void editor.putOnSite()}
                        >
                            <Globe aria-hidden="true" />
                            {status === 'archived'
                                ? 'Put back on the site'
                                : 'Put on the site'}
                        </Button>
                    )}
                </ActionBar>
            </form>

            <section
                aria-labelledby="series-more-actions"
                className="mt-16 max-w-3xl border-t border-border pt-8"
            >
                <h2 id="series-more-actions" className="text-xl font-semibold">
                    {onSite
                        ? 'Taking it off the site'
                        : 'Don’t need this series?'}
                </h2>
                <p className="mt-2 text-base text-muted-foreground">
                    {onSite && saver.dirty
                        ? 'Save or discard your changes first.'
                        : onSite
                          ? 'Take it off the site to work on it as a draft, or hide it to keep it here without showing it. You can put it back at any time. Orders already placed are not changed.'
                          : 'Move it to the trash. You can get it back from the Trash at any time, just as it was.'}
                </p>
                <div className="mt-4 flex flex-wrap gap-3">
                    {onSite && (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className={TOUCH}
                                disabled={saver.dirty || editor.working}
                                onClick={() => setConfirming('take-off')}
                            >
                                Take off the site
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className={TOUCH}
                                disabled={saver.dirty || editor.working}
                                onClick={() => setConfirming('hide')}
                            >
                                <EyeOff aria-hidden="true" />
                                Hide it
                            </Button>
                        </>
                    )}
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        className={TOUCH}
                        disabled={(onSite && saver.dirty) || editor.working}
                        onClick={() => setConfirming('trash')}
                    >
                        <Trash2 aria-hidden="true" />
                        Move to trash
                    </Button>
                </div>
            </section>

            <ConfirmDialog
                open={confirming === 'take-off'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Take this series off the site?"
                description="Visitors will no longer see it, and nobody can order from it. It stays here as a draft, with everything you wrote and its photos, and you can put it back at any time."
                confirmLabel="Take off the site"
                onConfirm={() => editor.takeOffSite()}
            />
            <ConfirmDialog
                open={confirming === 'hide'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Hide this series?"
                description="Visitors will no longer see it, and nobody can order from it. It is kept here, marked Hidden, and you can put it back on the site at any time."
                confirmLabel="Hide it"
                onConfirm={() => editor.hide()}
            />
            <ConfirmDialog
                open={confirming === 'trash'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Move this series to the trash?"
                description={
                    onSite
                        ? 'It comes off the site. Nothing is deleted: you can restore it from the Trash, and it comes back on the site just as it was.'
                        : 'Nothing is deleted: you can restore it from the Trash at any time, just as it was.'
                }
                confirmLabel="Move to trash"
                onConfirm={() => editor.trash()}
            />

            <RecordSaverDialogs saver={saver} />
        </>
    );
}
