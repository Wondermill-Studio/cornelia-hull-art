import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, EyeOff, Globe, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { errorLinks, goToField } from '@/components/studio/artwork/error-links';
import { ArtworkSectionFields } from '@/components/studio/artwork/fields';
import { TOUCH } from '@/components/studio/artwork/photos-field';
import { MissingList } from '@/components/studio/artwork/review';
import { ARTWORK_SECTIONS } from '@/components/studio/artwork/sections';
import type {
    ArtworkLimits,
    ArtworkOptions,
    PieceProps,
} from '@/components/studio/artwork/types';
import { ViewOnSite } from '@/components/studio/artwork/view-on-site';
import { useArtworkEditor } from '@/components/studio/artwork/use-artwork-editor';
import type { Missing } from '@/components/studio/artwork/use-artwork-editor';
import {
    ActionBar,
    ConfirmDialog,
    PageHeader,
    PieceFlag,
    SaveState,
    StatusLabel,
} from '@/components/studio';
import type { StudioStatus } from '@/components/studio';
import {
    RecordSaverDialogs,
    SaveProblemNotice,
} from '@/components/studio/record-saver-dialogs';
import { Button } from '@/components/ui/button';
import { afterDialogs } from '@/lib/after-dialogs';
import { cn } from '@/lib/utils';
import { index } from '@/routes/studio/artwork';

type Props = {
    piece: PieceProps;
    options: ArtworkOptions;
    limits: ArtworkLimits;
};

/**
 * Editing one piece: every part on one screen, under headings (plan section
 * 7). The same parts as the wizard, through the same editor state.
 *
 * A draft (or a hidden piece) saves itself as she works. A piece on the site
 * keeps her changes here, photographs included, until she presses Save
 * changes; Discard changes leaves the site exactly as it was. Putting it on
 * the site, taking it off, hiding it and moving it to the trash are buttons
 * of their own. "View on site" opens its public page in another tab. Beside
 * its status, a flag each for "Featured" and "Turn it over" when she has
 * chosen them for the piece (as last saved).
 */
export default function EditArtwork({ piece, options, limits }: Props) {
    const editor = useArtworkEditor(piece);
    const { saver, onSite, record, values } = editor;
    const [moreOpen, setMoreOpen] = useState(false);
    const [confirming, setConfirming] = useState<
        'take-off' | 'hide' | 'trash' | null
    >(null);
    const alertRef = useRef<HTMLElement & HTMLDivElement>(null);
    const status = record.status as StudioStatus;

    // A refusal met while a confirmation is open is shown once it has
    // gone: until then the page is hidden from assistive technology, and
    // the closing dialog would take the focus back.
    const [message, setShownMessage] = useState(editor.message);

    useEffect(() => {
        if (!editor.message) {
            setShownMessage(null);

            return;
        }

        const said = editor.message;

        return afterDialogs(
            () => true,
            () => setShownMessage(said),
        );
    }, [editor.message]);

    useEffect(() => {
        if (message) {
            // Centred, so the bar at the bottom never covers it.
            alertRef.current?.focus({ preventScroll: true });
            alertRef.current?.scrollIntoView({ block: 'center' });
        }
    }, [message]);

    const go = (item: Missing) => goToField(item, () => setMoreOpen(true));
    const links = errorLinks(saver.errors, values);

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
                All pieces
            </Link>

            <PageHeader
                title={editor.title}
                description={
                    onSite
                        ? 'This piece is on the site. Your changes, photos included, stay here until you press Save changes.'
                        : status === 'archived'
                          ? 'This piece is hidden: kept here, not on the site. Your changes save themselves as you work.'
                          : 'This piece is a draft, not on the site. Your changes save themselves as you work.'
                }
                action={
                    <div className="flex flex-wrap items-start justify-end gap-x-4 gap-y-3">
                        {/* Where it stands, then what she has chosen for it
                            on the home page, as last saved. */}
                        <div
                            data-slot="piece-flags"
                            className="flex min-h-11 flex-wrap items-center justify-end gap-2"
                        >
                            <StatusLabel
                                status={status}
                                label={
                                    typeof record.status_label === 'string'
                                        ? record.status_label
                                        : status
                                }
                            />
                            {record.values.is_featured && (
                                <PieceFlag kind="featured" />
                            )}
                            {record.turn_it_over?.chosen && (
                                <PieceFlag kind="turn-it-over" />
                            )}
                            {editor.collectionCover?.in_use && (
                                <PieceFlag kind="collection-cover" />
                            )}
                        </div>
                        <ViewOnSite
                            site={record.site}
                            unsaved={onSite && saver.dirty}
                        />
                    </div>
                }
            />

            <SaveProblemNotice saver={saver} />

            <form
                onSubmit={submit}
                noValidate
                className="max-w-3xl"
                data-slot="artwork-form"
            >
                <div className="grid gap-14">
                    {ARTWORK_SECTIONS.map((section) => (
                        <section
                            key={section.id}
                            id={`section-${section.id}`}
                            aria-labelledby={`section-${section.id}-title`}
                            data-section={section.id}
                            className="grid gap-6"
                        >
                            <div className="border-b border-border pb-3">
                                <h2
                                    id={`section-${section.id}-title`}
                                    className="text-2xl font-semibold"
                                >
                                    {section.title}
                                </h2>
                                <p className="mt-1 text-base text-muted-foreground">
                                    {section.description}
                                </p>
                            </div>
                            <ArtworkSectionFields
                                section={section.id}
                                editor={editor}
                                options={options}
                                limits={limits}
                                moreOpen={moreOpen}
                                onMoreOpenChange={setMoreOpen}
                            />
                        </section>
                    ))}

                    {/* A refused "Put on the site" is answered in this
                        one box, not in a second list under it. */}
                    {!onSite && (
                        <MissingList
                            missing={editor.missing}
                            onGo={go}
                            headingLevel={2}
                            refused={editor.publishRefusal}
                            also={links}
                            alertRef={alertRef}
                        />
                    )}
                </div>

                {message && editor.publishRefusal === null && (
                    <div
                        ref={alertRef}
                        role="alert"
                        tabIndex={-1}
                        data-slot="artwork-message"
                        className="mt-8 space-y-3 rounded-sm border-l-4 border-destructive pl-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <p className="text-base font-medium text-destructive-foreground">
                            {message}
                        </p>
                        {links.length > 0 && (
                            <ul className="list-disc space-y-1 pl-6 text-base">
                                {links.map((item) => (
                                    <li key={item.key}>
                                        <a
                                            href={`#${item.targetId}`}
                                            onClick={(event) => {
                                                event.preventDefault();
                                                go(item);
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
                aria-labelledby="artwork-more-actions"
                className="mt-16 max-w-3xl border-t border-border pt-8"
            >
                <h2 id="artwork-more-actions" className="text-xl font-semibold">
                    {onSite
                        ? 'Taking it off the site'
                        : 'Don’t need this piece?'}
                </h2>
                <p className="mt-2 text-base text-muted-foreground">
                    {onSite && saver.dirty
                        ? 'Save or discard your changes first.'
                        : onSite
                          ? 'Take it off the site to work on it as a draft, or hide it to keep it here without showing it. You can put it back at any time.'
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
                                Take off the site…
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
                                Hide it…
                            </Button>
                        </>
                    )}
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        className={cn(TOUCH)}
                        disabled={(onSite && saver.dirty) || editor.working}
                        onClick={() => setConfirming('trash')}
                    >
                        <Trash2 aria-hidden="true" />
                        Move to trash…
                    </Button>
                </div>
            </section>

            <ConfirmDialog
                open={confirming === 'take-off'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Take this piece off the site?"
                description="Visitors will no longer see it. It stays here as a draft, with everything you wrote and its photos, and you can put it back at any time."
                confirmLabel="Take off the site"
                onConfirm={() => editor.takeOffSite()}
            />
            <ConfirmDialog
                open={confirming === 'hide'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Hide this piece?"
                description="Visitors will no longer see it. It is kept here, marked Hidden, for your records, and you can put it back on the site at any time."
                confirmLabel="Hide it"
                onConfirm={() => editor.hide()}
            />
            <ConfirmDialog
                open={confirming === 'trash'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Move this piece to the trash?"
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
