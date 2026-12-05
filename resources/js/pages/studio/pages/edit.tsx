import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import {
    ActionBar,
    Field,
    PageHeader,
    SaveState,
    showUndoMessage,
    StatusLabel,
} from '@/components/studio';
import type { StudioStatus } from '@/components/studio';
import {
    RecordSaverDialogs,
    SaveProblemNotice,
} from '@/components/studio/record-saver-dialogs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useRecordSaver } from '@/hooks/use-record-saver';
import type { ActionResult } from '@/lib/saving/save-queue';
import type { RecordState } from '@/lib/saving/transport';
import { cn } from '@/lib/utils';
import { index, publish, save, unpublish } from '@/routes/studio/pages';

type PageValues = {
    title: string;
    intro: string;
};

type Props = {
    page: RecordState<PageValues> & { id: number; isSystem: boolean };
    limits: { title: number; intro: number };
};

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
 * Editing one page's title and introduction (work package 5, where the save
 * mechanism is proven; work package 9 adds the body and pictures here).
 *
 * A draft saves itself as she types. A page on the site keeps her changes in
 * the editor until she presses Save changes, and Discard changes leaves it
 * exactly as it was. Putting it on the site and taking it off are buttons of
 * their own, never a side effect of saving.
 */
export default function EditPage({ page, limits }: Props) {
    const saver = useRecordSaver<PageValues>({
        record: { type: 'page', id: page.id },
        noun: 'page',
        initial: page,
        saveUrl: save.url(page.id),
        modeFor: (record) => (record.status === 'draft' ? 'auto' : 'manual'),
    });
    const [message, setMessage] = useState<string | null>(null);
    const [working, setWorking] = useState(false);

    const { values, record, errors } = saver;
    const status = record.status as StudioStatus;
    const onSite = status === 'published';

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

    const putOnSite = () =>
        void run(publish.url(page.id), "The page can't go on the site yet.");

    const takeOffSite = async () => {
        if (
            await run(unpublish.url(page.id), 'The page is still on the site.')
        ) {
            showUndoMessage({
                message: 'The page was taken off the site.',
                undoLabel: 'Put it back',
                onUndo: putOnSite,
            });
        }
    };

    const discard = () => {
        const discarded = saver.discard();
        setMessage(null);
        showUndoMessage({
            message: 'Your changes were discarded.',
            undoLabel: 'Bring them back',
            onUndo: () => saver.setValues(discarded),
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
            <Head title={record.values.title || 'Untitled page'} />

            <Link
                href={index()}
                className="mb-6 inline-flex items-center gap-2 rounded-sm text-base font-medium text-muted-foreground underline-offset-4 outline-none hover:text-foreground hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <ArrowLeft aria-hidden="true" className="size-5" />
                All pages
            </Link>

            <PageHeader
                title={record.values.title || 'Untitled page'}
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
                        {onSite && (
                            <Button
                                type="button"
                                variant="outline"
                                className="text-base"
                                disabled={working || saver.dirty}
                                onClick={() => void takeOffSite()}
                            >
                                Take off the site
                            </Button>
                        )}
                    </div>
                }
            />

            <SaveProblemNotice saver={saver} />

            <form onSubmit={submit} noValidate className="max-w-prose">
                <div className="space-y-8">
                    <Field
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
                            className={cn(
                                'w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground',
                                'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring',
                                'aria-invalid:border-destructive',
                            )}
                        />
                    </Field>
                </div>

                {message && (
                    <p
                        role="alert"
                        className="mt-8 text-base font-medium text-destructive-foreground"
                    >
                        {message}
                    </p>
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
                                onClick={discard}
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
                            onClick={putOnSite}
                        >
                            Put on the site
                        </Button>
                    )}
                </ActionBar>
            </form>

            <RecordSaverDialogs saver={saver} />
        </>
    );
}
