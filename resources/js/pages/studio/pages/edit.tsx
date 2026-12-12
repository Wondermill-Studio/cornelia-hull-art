import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, ChevronDown, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { RICH_TEXT_PRESETS } from '@/components/rich-text/features';
import { LazyRichTextEditor } from '@/components/rich-text/lazy-rich-text-editor';
import { RichTextBlocks } from '@/components/rich-text/rich-text-blocks';
import type {
    RichTextBlock,
    RichTextFeature,
    RichTextPictures,
} from '@/components/rich-text/types';
import {
    ActionBar,
    ConfirmDialog,
    Field,
    PageHeader,
    SaveState,
    showUndoMessage,
    StatusLabel,
} from '@/components/studio';
import type { StudioStatus } from '@/components/studio';
import { ViewOnSite } from '@/components/studio/artwork/view-on-site';
import {
    RecordSaverDialogs,
    SaveProblemNotice,
} from '@/components/studio/record-saver-dialogs';
import { usePagePictures } from '@/components/studio/pages/page-pictures';
import type { PageValues } from '@/components/studio/pages/page-pictures';
import {
    AddPictureDialog,
    PicturesField,
} from '@/components/studio/pages/pictures-field';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { useClearWhenResolved } from '@/hooks/use-clear-when-resolved';
import { useRecordSaver } from '@/hooks/use-record-saver';
import { discardRefusal } from '@/lib/saving/discard-refusal';
import type { ActionResult } from '@/lib/saving/save-queue';
import type { RecordState } from '@/lib/saving/transport';
import { cn } from '@/lib/utils';
import {
    discard as discardWaiting,
    index,
    moveToTrash,
    publish,
    restore,
    save,
    unpublish,
} from '@/routes/studio/pages';

type Props = {
    page: RecordState<PageValues> & { id: number; isSystem: boolean };
    /** The server's limits (App\Saving\PageForm), the one source for each. */
    limits: {
        title: number;
        intro: number;
        body: number;
        metaDescription: number;
        /** What a picture shows, at most this many characters. */
        altText: number;
        photoBytes: number;
    };
};

/** Where each field's message leads. */
const FIELD_IDS: Record<keyof PageValues, string> = {
    title: 'page-title',
    intro: 'page-intro',
    body: 'page-body',
    meta_description: 'page-meta-description',
    pictures: 'page-pictures',
    removed_pictures: 'page-pictures',
};

/**
 * The main text's formatting. Pictures are the page's own photographs,
 * placed by number (`picture`), never pictures by address (`image`): the
 * server keeps only those (App\Support\PictureNodes).
 */
const MAIN_TEXT: readonly RichTextFeature[] = [
    ...RICH_TEXT_PRESETS.default.filter((feature) => feature !== 'image'),
    'picture',
];

const TEXTAREA_CLASS = cn(
    'w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground',
    'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring',
    'aria-invalid:border-destructive',
);

function refusal(result: ActionResult, fallback: string): string {
    if (result.ok) {
        return '';
    }

    switch (result.reason) {
        case 'invalid':
            return result.message ?? fallback;
        case 'offline':
            return 'The studio could not be reached. It will keep trying.';
        case 'signed-out':
            return 'You were signed out. Sign in again, then try once more.';
        case 'conflict':
            return 'This page was changed somewhere else.';
        case 'unsaved':
            return 'Your latest changes are not saved yet, so nothing else was done.';
        default:
            return fallback;
    }
}

/**
 * Editing one page: title, introduction, main text and, under More details,
 * the description for search engines (work packages 5 and 9).
 *
 * A draft saves itself as she types. A page on the site keeps her changes in
 * the editor until she presses Save changes, and Discard changes leaves it
 * exactly as it was. Putting it on the site and taking it off are buttons of
 * their own, never a side effect of saving. "How it will look" shows what is
 * saved, through the same renderer the site uses.
 */
export default function EditPage({ page, limits }: Props) {
    const { auth } = usePage().props;
    // Pictures on their way: leaving is not settled while there are any.
    const sendingPictures = useRef(0);
    const saver = useRecordSaver<PageValues>({
        record: { type: 'page', id: page.id },
        noun: 'page',
        initial: page,
        saveUrl: save.url(page.id),
        modeFor: (record) => (record.status === 'draft' ? 'auto' : 'manual'),
        // Leaving with changes discarded drops pictures added meanwhile too.
        discardUrl: discardWaiting.url(page.id),
        uploads: { count: sendingPictures, noun: 'picture' },
    });
    const pictures = usePagePictures({
        saver,
        pageId: page.id,
        userId: auth.user.id,
    });
    const busyPictures = pictures.uploads.busyUploads;

    useEffect(() => {
        sendingPictures.current = busyPictures;
    }, [busyPictures]);
    const [message, setMessage] = useState<string | null>(null);
    const [working, setWorking] = useState(false);
    const [moreOpen, setMoreOpen] = useState(false);
    // Taking a page off the site and moving it to the trash are asked about
    // first, as they are for a piece.
    const [confirming, setConfirming] = useState<'take-off' | 'trash' | null>(
        null,
    );
    const alertRef = useRef<HTMLDivElement>(null);

    const { values, record, errors } = saver;
    const stored = record.values;
    const status = record.status as StudioStatus;
    const onSite = status === 'published';
    const slug = typeof record.slug === 'string' ? record.slug : null;
    const title = stored.title || 'Untitled page';
    // A message about the description opens More details by itself.
    const showMore = moreOpen || Boolean(errors.meta_description);

    // A refusal is said where she can see it, with a way to each field.
    useEffect(() => {
        if (message) {
            // Centred, so the bar at the bottom of the window never covers it.
            alertRef.current?.focus({ preventScroll: true });
            alertRef.current?.scrollIntoView({ block: 'center' });
        }
    }, [message]);

    const focusField = (field: keyof PageValues) => {
        if (field === 'meta_description') {
            setMoreOpen(true);
        }

        // After More details has opened.
        window.requestAnimationFrame(() => {
            const element = document.getElementById(FIELD_IDS[field]);
            element?.focus({ preventScroll: true });
            element?.scrollIntoView({ block: 'center' });
        });
    };

    /** Each message: the field, its words, where it leads. */
    const fieldErrors: Array<[string, string, string]> = (
        Object.keys(FIELD_IDS) as Array<keyof PageValues>
    )
        .filter((field) => errors[field])
        .map((field) => [field, errors[field] as string, FIELD_IDS[field]]);

    // Each picture's own message leads to its description.
    values.pictures.forEach((picture, index) => {
        const text = errors[`pictures.${index}.alt_text`];

        if (text) {
            fieldErrors.push([
                `pictures.${index}`,
                `Picture ${index + 1}: ${text}`,
                `picture-${picture.id}-alt`,
            ]);
        }
    });

    // Put right, the refusal has nothing left to say.
    useClearWhenResolved(message, fieldErrors.length, () => setMessage(null));

    const focusId = (id: string) =>
        window.requestAnimationFrame(() => {
            const element = document.getElementById(id);
            element?.focus({ preventScroll: true });
            element?.scrollIntoView({ block: 'center' });
        });

    const run = async (url: string, fallback: string) => {
        setWorking(true);
        setMessage(null);
        const result = await saver.action(url);
        setWorking(false);

        if (!result.ok) {
            setMessage(refusal(result, fallback));
        }

        return result.ok;
    };

    const putOnSite = async () => {
        if (
            await run(
                publish.url(page.id),
                'The page can’t go on the site yet.',
            )
        ) {
            const name = (saver.record.values.title || '').trim() || 'The page';
            showUndoMessage({
                message: `“${name}” is on the site now.`,
                undoLabel: 'Take it off again',
                onUndo: () =>
                    void run(
                        unpublish.url(page.id),
                        'The page is still on the site.',
                    ),
            });
        }
    };

    const takeOffSite = async () => {
        if (
            await run(unpublish.url(page.id), 'The page is still on the site.')
        ) {
            showUndoMessage({
                message:
                    'The page was taken off the site. It is a draft again.',
                undoLabel: 'Put it back',
                onUndo: () => void putOnSite(),
            });
        }
    };

    /**
     * Back to what is on the site, here and there: added pictures go too.
     * If the server did not let them go, her changes are put back as they
     * were and she is told.
     */
    const discard = async () => {
        // Her changes leave the editor first, so asking the server cannot
        // save them on the way (an action saves what is waiting).
        const discarded = saver.discard();
        setMessage(null);
        const result = await saver.action(discardWaiting.url(page.id));

        if (!result.ok) {
            saver.setValues(discarded);
            setMessage(discardRefusal(result, 'page'));

            return;
        }

        pictures.uploads.forgetFinishedUploads();

        showUndoMessage({
            message:
                'Your changes were discarded. The page on the site is as it was.',
            undoLabel: 'Bring them back',
            onUndo: () => saver.setValues(discarded),
        });
    };

    const trash = async () => {
        const label = values.title.trim() || 'Untitled page';
        setMessage(null);

        // A draft saves what she typed first, so nothing is held back.
        if (!(await saver.flush())) {
            setMessage(
                'Your latest changes are not saved yet, so the page was not moved to the trash.',
            );

            return;
        }

        // Settles when the server has answered, so the dialog that asked
        // can wait with it (ConfirmDialog).
        await new Promise<void>((answered) => {
            router.delete(moveToTrash.url(page.id), {
                onFinish: () => answered(),
                onSuccess: () =>
                    showUndoMessage({
                        message: `“${label}” was moved to the trash.`,
                        onUndo: () =>
                            router.post(
                                restore.url(page.id),
                                {},
                                { preserveScroll: true },
                            ),
                    }),
            });
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (onSite) {
            setMessage(null);
            void saver.save();
        } else {
            void saver.flush();
        }
    };

    return (
        <>
            <Head title={title} />

            <Link
                href={index()}
                className="mb-6 inline-flex items-center gap-2 rounded-sm text-base font-medium text-muted-foreground underline-offset-4 outline-none hover:text-foreground hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <ArrowLeft aria-hidden="true" className="size-5" />
                All pages
            </Link>

            <PageHeader
                title={title}
                description={
                    onSite
                        ? 'This page is on the site. Your changes stay here until you press Save changes.'
                        : 'This page is a draft, not on the site. Your changes save themselves as you type.'
                }
                action={
                    <div className="flex flex-wrap items-center gap-3">
                        <StatusLabel
                            status={status}
                            label={
                                typeof record.status_label === 'string'
                                    ? record.status_label
                                    : status
                            }
                        />
                        {onSite && slug !== null && (
                            <ViewOnSite
                                site={{ url: `/${slug}`, reason: null }}
                                unsaved={saver.dirty}
                                noun="page"
                            />
                        )}
                        {onSite && (
                            <Button
                                type="button"
                                variant="outline"
                                className="text-base"
                                disabled={working || saver.dirty}
                                onClick={() => setConfirming('take-off')}
                            >
                                Take off the site…
                            </Button>
                        )}
                    </div>
                }
            />

            <SaveProblemNotice saver={saver} />

            <form onSubmit={submit} noValidate className="max-w-prose">
                <div className="space-y-8">
                    <Field
                        id={FIELD_IDS.title}
                        label="Title"
                        hint="As it appears at the top of the page and in the menu."
                        error={errors.title}
                        required
                    >
                        <Input
                            name="title"
                            value={values.title}
                            autoComplete="off"
                            className="h-12 text-lg"
                            onChange={(event) =>
                                saver.set('title', event.target.value)
                            }
                        />
                    </Field>

                    <Field
                        id={FIELD_IDS.intro}
                        label="Introduction"
                        hint={`A sentence or two at the top of the page, up to ${limits.intro} characters.`}
                        error={errors.intro}
                        optional
                    >
                        <textarea
                            name="intro"
                            rows={4}
                            value={values.intro}
                            onChange={(event) =>
                                saver.set('intro', event.target.value)
                            }
                            className={TEXTAREA_CLASS}
                        />
                    </Field>

                    <MainTextField
                        value={values.body}
                        onChange={pictures.setBody}
                        error={errors.body}
                        maxLength={limits.body}
                        pictures={pictures.editorPictures}
                    />

                    <PicturesField
                        saver={saver}
                        pictures={pictures}
                        onSite={onSite}
                        altMax={limits.altText}
                    />

                    <Collapsible open={showMore} onOpenChange={setMoreOpen}>
                        <CollapsibleTrigger asChild>
                            <Button
                                type="button"
                                variant="ghost"
                                className="-ml-3 gap-2 text-base"
                            >
                                <ChevronDown
                                    aria-hidden="true"
                                    className={cn(
                                        'size-5 transition-transform',
                                        showMore && 'rotate-180',
                                    )}
                                />
                                More details
                            </Button>
                        </CollapsibleTrigger>
                        <CollapsibleContent className="mt-4 space-y-6">
                            <Field
                                id={FIELD_IDS.meta_description}
                                label="Description for search engines"
                                hint={`One short sentence that search engines may show under the page’s name, up to ${limits.metaDescription} characters. You can leave it empty.`}
                                error={errors.meta_description}
                                optional
                            >
                                <textarea
                                    name="meta_description"
                                    rows={2}
                                    value={values.meta_description}
                                    onChange={(event) =>
                                        saver.set(
                                            'meta_description',
                                            event.target.value,
                                        )
                                    }
                                    className={TEXTAREA_CLASS}
                                />
                            </Field>

                            <p
                                data-slot="page-address"
                                className="text-base text-muted-foreground"
                            >
                                {slug
                                    ? `Its address on the site ends in /${slug}. The address never changes, so links to the page keep working.`
                                    : 'The page gets its address on the site from its title, the first time you put it on the site. After that the address never changes, so links to the page keep working.'}
                            </p>
                        </CollapsibleContent>
                    </Collapsible>
                </div>

                {message && (
                    <div
                        ref={alertRef}
                        role="alert"
                        tabIndex={-1}
                        className="mt-8 space-y-3 rounded-sm border-l-4 border-destructive pl-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <p className="text-base font-medium text-destructive-foreground">
                            {message}
                        </p>
                        {fieldErrors.length > 0 && (
                            <ul className="list-disc space-y-1 pl-6 text-base">
                                {fieldErrors.map(([field, text, id]) => (
                                    <li key={field}>
                                        <a
                                            href={`#${id}`}
                                            onClick={(event) => {
                                                event.preventDefault();

                                                if (field in FIELD_IDS) {
                                                    focusField(
                                                        field as keyof PageValues,
                                                    );
                                                } else {
                                                    focusId(id);
                                                }
                                            }}
                                            className="rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                                        >
                                            {text}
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
                                disabled={!saver.canDiscard}
                                onClick={() => void discard()}
                            >
                                Discard changes
                            </Button>
                            <Button
                                type="submit"
                                size="lg"
                                disabled={!saver.dirty || saver.busy}
                            >
                                Save changes
                            </Button>
                        </>
                    ) : (
                        <Button
                            type="button"
                            size="lg"
                            disabled={working}
                            onClick={() => void putOnSite()}
                        >
                            Put on the site
                        </Button>
                    )}
                </ActionBar>
            </form>

            <AddPictureDialog pictures={pictures} altMax={limits.altText} />

            <Preview
                title={title}
                intro={stored.intro}
                blocks={(record as { preview?: RichTextBlock[] }).preview ?? []}
                note={
                    onSite
                        ? saver.dirty
                            ? 'This is what is on the site now. Your changes show here once you save them.'
                            : 'This is what is on the site now.'
                        : 'This is the page as it is saved. It is not on the site yet.'
                }
            />

            <section
                aria-labelledby="page-remove"
                className="mt-16 max-w-prose border-t border-border pt-8"
            >
                {page.isSystem ? (
                    <>
                        <h2 id="page-remove" className="text-xl font-semibold">
                            This page stays
                        </h2>
                        <p className="mt-2 text-base text-muted-foreground">
                            {title} is one of your site’s own pages, so it can’t
                            be moved to the trash. You can change its words at
                            any time.
                        </p>
                    </>
                ) : (
                    <>
                        <h2 id="page-remove" className="text-xl font-semibold">
                            Don’t need this page?
                        </h2>
                        <p
                            id="page-remove-hint"
                            className="mt-2 text-base text-muted-foreground"
                        >
                            {onSite && saver.dirty
                                ? 'Save or discard your changes first.'
                                : 'Move it to the trash, and it is no longer on the site. You can get it back from the Trash at any time, just as it was.'}
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            className="mt-4 text-base"
                            aria-describedby="page-remove-hint"
                            disabled={onSite && saver.dirty}
                            onClick={() => setConfirming('trash')}
                        >
                            <Trash2 aria-hidden="true" />
                            Move to trash…
                        </Button>
                    </>
                )}
            </section>

            <ConfirmDialog
                open={confirming === 'take-off'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Take this page off the site?"
                description="Visitors will no longer see it. It stays here as a draft, with everything you wrote and its pictures, and you can put it back at any time."
                confirmLabel="Take off the site"
                onConfirm={() => takeOffSite()}
            />
            <ConfirmDialog
                open={confirming === 'trash'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Move this page to the trash?"
                description={
                    onSite
                        ? 'It comes off the site. Nothing is deleted: you can restore it from the Trash, and it comes back on the site just as it was.'
                        : 'Nothing is deleted: you can restore it from the Trash at any time, just as it was.'
                }
                confirmLabel="Move to trash"
                onConfirm={() => trash()}
            />

            <RecordSaverDialogs saver={saver} />
        </>
    );
}

/**
 * The main text, labelled like a Field. Field cannot wrap the editor: its
 * writing area is not a form control, so a <label for> does not reach it.
 */
function MainTextField({
    value,
    onChange,
    error,
    maxLength,
    pictures,
}: {
    value: string;
    onChange: (html: string) => void;
    error?: string;
    maxLength: number;
    pictures: RichTextPictures;
}) {
    const id = FIELD_IDS.body;

    return (
        <div
            data-slot="studio-field"
            data-invalid={error ? true : undefined}
            className={cn(
                'grid gap-2',
                error && 'border-l-4 border-destructive pl-4',
            )}
        >
            <p
                id={`${id}-label`}
                className="text-base leading-snug font-semibold"
            >
                Main text
            </p>
            <p id={`${id}-hint`} className="text-base text-muted-foreground">
                The rest of the page. Use the buttons above the text for
                headings, bold, lists, quotes, links and pictures.
            </p>
            {error && (
                <p
                    id={`${id}-error`}
                    className="text-base font-medium text-destructive-foreground"
                >
                    {error}
                </p>
            )}
            <LazyRichTextEditor
                id={id}
                value={value}
                onChange={onChange}
                features={MAIN_TEXT}
                pictures={pictures}
                maxLength={maxLength}
                minHeight="20rem"
                aria-labelledby={`${id}-label`}
                aria-describedby={
                    error ? `${id}-error ${id}-hint` : `${id}-hint`
                }
                invalid={Boolean(error)}
            />
        </div>
    );
}

/**
 * "How it will look": the saved page through RichTextBlocks, the read-only
 * renderer the public site uses, from the blocks the server made of the
 * stored text (App\Pages\PageBodyRenderer::forStudio: its pictures through
 * the studio's private addresses). Only stored text, which the server has
 * cleaned, is ever shown here.
 */
function Preview({
    title,
    intro,
    blocks,
    note,
}: {
    title: string;
    intro: string;
    blocks: RichTextBlock[];
    note: string;
}) {
    return (
        <section aria-labelledby="page-preview" className="mt-16 max-w-prose">
            <h2 id="page-preview" className="text-2xl font-semibold">
                How it will look
            </h2>
            <p className="mt-2 text-base text-muted-foreground">
                {note} The site shows it in its own colours and lettering.
            </p>
            <article
                data-slot="page-preview"
                className="mt-4 rounded-xl border border-border bg-card p-6 text-card-foreground sm:p-8"
            >
                <h3 className="text-3xl font-semibold text-balance">{title}</h3>
                {intro && (
                    <p className="mt-4 text-lg whitespace-pre-line">{intro}</p>
                )}
                {blocks.length > 0 ? (
                    <RichTextBlocks
                        blocks={blocks}
                        className="mt-6"
                        data-slot="page-preview-body"
                    />
                ) : (
                    <p className="mt-6 text-base text-muted-foreground italic">
                        No main text yet.
                    </p>
                )}
            </article>
        </section>
    );
}
