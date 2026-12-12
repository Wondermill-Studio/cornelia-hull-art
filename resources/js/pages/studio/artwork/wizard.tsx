import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Globe, ImagePlus, Upload } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { errorLinks, goToField } from '@/components/studio/artwork/error-links';
import { ArtworkSectionFields } from '@/components/studio/artwork/fields';
import { TOUCH } from '@/components/studio/artwork/photos-field';
import { MissingList, PieceReview } from '@/components/studio/artwork/review';
import {
    ARTWORK_SECTIONS,
    sectionOf,
    WIZARD_STEPS,
} from '@/components/studio/artwork/sections';
import type {
    ArtworkLimits,
    ArtworkOptions,
    PieceProps,
    WizardStep,
} from '@/components/studio/artwork/types';
import {
    forgetHandedOffFiles,
    handedOffTo,
    handOffFiles,
    useArtworkEditor,
} from '@/components/studio/artwork/use-artwork-editor';
import type { Missing } from '@/components/studio/artwork/use-artwork-editor';
import { ActionBar, SaveState } from '@/components/studio';
import {
    RecordSaverDialogs,
    SaveProblemNotice,
} from '@/components/studio/record-saver-dialogs';
import { Button } from '@/components/ui/button';
import { newSaveId } from '@/lib/saving/transport';
import { cn } from '@/lib/utils';
import { edit, index, store, wizard } from '@/routes/studio/artwork';

type Props = {
    /** Null before the first step forward: nothing is made until then. */
    piece: PieceProps | null;
    step: WizardStep;
    options: ArtworkOptions;
    limits: ArtworkLimits;
};

/**
 * "Add a piece": the parts of a piece one at a time (photos, what it is,
 * details, selling), then a review of the piece as it will read and what is
 * still missing (plan section 7). The same parts, state and saving as the
 * edit form.
 *
 * The draft is made at her first step forward, choosing photos or pressing
 * Next, and from then on every change saves itself. She can leave at any
 * point and carry on later from Home or the Artwork list; the address keeps
 * the step she is on.
 */
export default function ArtworkWizard(props: Props) {
    if (props.piece === null) {
        return <WizardStart />;
    }

    return (
        <WizardForPiece key={props.piece.id} {...props} piece={props.piece} />
    );
}

function StepList({
    current,
    onChoose,
    disabled = false,
}: {
    current: WizardStep;
    onChoose: (step: WizardStep) => void;
    disabled?: boolean;
}) {
    return (
        <nav aria-label="Steps" className="mb-8">
            <ol className="flex flex-wrap gap-2" data-slot="wizard-steps">
                {WIZARD_STEPS.map((step, index) => (
                    <li key={step.id}>
                        <button
                            type="button"
                            disabled={disabled}
                            aria-current={
                                step.id === current ? 'step' : undefined
                            }
                            onClick={() => onChoose(step.id)}
                            className={cn(
                                'inline-flex min-h-11 items-center gap-2 rounded-full border border-border px-4 text-base outline-none focus-visible:ring-[3px] focus-visible:ring-ring disabled:opacity-50',
                                step.id === current
                                    ? 'border-primary bg-primary font-semibold text-primary-foreground'
                                    : 'bg-background hover:bg-accent',
                            )}
                        >
                            <span aria-hidden="true">{index + 1}.</span>
                            {step.title}
                        </button>
                    </li>
                ))}
            </ol>
        </nav>
    );
}

function WizardHeading({ title, step }: { title: string; step: WizardStep }) {
    const at = WIZARD_STEPS.findIndex((item) => item.id === step);
    const ref = useRef<HTMLHeadingElement>(null);

    useEffect(() => {
        // Each new step starts at the top, read from its heading.
        if (
            document.activeElement &&
            document.activeElement !== document.body
        ) {
            ref.current?.focus({ preventScroll: true });
        }

        window.scrollTo({ top: 0 });
    }, [step]);

    return (
        <div className="mb-2">
            <p className="text-base text-muted-foreground">
                Step {at + 1} of {WIZARD_STEPS.length}
            </p>
            <h2
                ref={ref}
                id="wizard-step"
                tabIndex={-1}
                data-slot="wizard-step-title"
                className="text-2xl font-semibold outline-none"
            >
                {title}
            </h2>
        </div>
    );
}

/**
 * The first step before the piece exists: choosing photos (or pressing
 * Next) makes the draft and carries on in it.
 */
function WizardStart() {
    const chooser = useRef<HTMLInputElement>(null);
    const [starting, setStarting] = useState(false);
    // Set at the first click, before React shows it: a second click in the
    // same moment finds it set and makes nothing.
    const started = useRef(false);
    // Names the draft for the server: the same start sent again opens it
    // rather than making a second (ArtworkController::store).
    const [startId] = useState(newSaveId);
    const [over, setOver] = useState(false);

    const begin = (step: WizardStep, files: File[] = []) => {
        if (started.current) {
            return;
        }

        started.current = true;
        setStarting(true);
        handOffFiles(files);
        let arrived = false;

        router.post(
            store.url(),
            { step, start_id: startId },
            {
                replace: true,
                onSuccess: (page) => {
                    const piece = (
                        page.props as { piece?: { id?: number } | null }
                    ).piece;

                    if (
                        page.component === 'studio/artwork/wizard' &&
                        piece?.id
                    ) {
                        arrived = true;
                        handedOffTo(piece.id);
                    }
                },
                onFinish: () => {
                    // Anywhere but the new piece: the files are forgotten,
                    // never sent to another piece later.
                    if (!arrived) {
                        forgetHandedOffFiles();
                        started.current = false;
                        setStarting(false);
                    }
                },
            },
        );
    };

    return (
        <>
            <Head title="Add a piece" />
            <WizardTop title="Add a piece" />

            <StepList
                current="photos"
                onChoose={(step) => begin(step)}
                disabled={starting}
            />

            <div className="max-w-3xl">
                <WizardHeading title="Photos" step="photos" />
                <p className="mb-6 text-lg text-muted-foreground">
                    {ARTWORK_SECTIONS[0].description}
                </p>

                <div
                    data-slot="photo-drop-zone"
                    onDragOver={(event) => {
                        if (
                            Array.from(event.dataTransfer.types).includes(
                                'Files',
                            )
                        ) {
                            event.preventDefault();
                            setOver(true);
                        }
                    }}
                    onDragLeave={() => setOver(false)}
                    onDrop={(event) => {
                        if (event.dataTransfer.files.length > 0) {
                            event.preventDefault();
                            setOver(false);
                            begin(
                                'photos',
                                Array.from(event.dataTransfer.files),
                            );
                        }
                    }}
                    className={cn(
                        'flex flex-col items-center gap-3 rounded-xl border-2 border-dashed border-border px-6 py-10 text-center',
                        over && 'border-ring bg-accent',
                    )}
                >
                    <ImagePlus
                        aria-hidden="true"
                        className="size-10 text-muted-foreground"
                    />
                    <p className="text-lg">
                        Drag photos here, or choose them from your computer.
                    </p>
                    <Button
                        type="button"
                        size="lg"
                        className={TOUCH}
                        disabled={starting}
                        onClick={() => chooser.current?.click()}
                    >
                        <Upload aria-hidden="true" />
                        Choose photos
                    </Button>
                    <input
                        ref={chooser}
                        type="file"
                        accept="image/*,.heic,.heif"
                        multiple
                        className="sr-only"
                        tabIndex={-1}
                        aria-label="Choose photos"
                        data-slot="photo-chooser"
                        onChange={(event) => {
                            const files = Array.from(event.target.files ?? []);
                            event.target.value = '';

                            if (files.length > 0) {
                                begin('photos', files);
                            }
                        }}
                    />
                </div>

                <ActionBar
                    status={
                        <p className="text-base text-muted-foreground">
                            {starting
                                ? 'Starting your piece…'
                                : 'Nothing is saved until you start.'}
                        </p>
                    }
                >
                    <Button
                        type="button"
                        size="lg"
                        className={TOUCH}
                        disabled={starting}
                        onClick={() => begin('about')}
                    >
                        Next: What it is
                        <ArrowRight aria-hidden="true" />
                    </Button>
                </ActionBar>
            </div>
        </>
    );
}

function WizardTop({ title }: { title: string }) {
    return (
        <>
            <Link
                href={index()}
                className="mb-6 inline-flex min-h-11 items-center gap-2 rounded-sm text-base font-medium text-muted-foreground underline-offset-4 outline-none hover:text-foreground hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <ArrowLeft aria-hidden="true" className="size-5" />
                All pieces
            </Link>
            <h1 className="mb-6 text-3xl font-semibold tracking-tight text-balance">
                {title}
            </h1>
        </>
    );
}

function WizardForPiece({
    piece,
    step: initialStep,
    options,
    limits,
}: Props & { piece: PieceProps }) {
    const editor = useArtworkEditor(piece);
    const { saver, values } = editor;
    const [step, setStep] = useState<WizardStep>(initialStep);
    const [moreOpen, setMoreOpen] = useState(false);
    const alertRef = useRef<HTMLElement & HTMLDivElement>(null);
    const at = WIZARD_STEPS.findIndex((item) => item.id === step);
    const section = ARTWORK_SECTIONS.find((item) => item.id === step) ?? null;

    useEffect(() => {
        if (editor.message) {
            alertRef.current?.focus({ preventScroll: true });
            alertRef.current?.scrollIntoView({ block: 'center' });
        }
    }, [editor.message]);

    const goTo = (next: WizardStep) => {
        // Each step saves what she did on it; she need not wait for it.
        void saver.flush();
        editor.setMessage(null);
        setStep(next);
        // The address keeps the step, for a reload or coming back later.
        window.history.replaceState(
            window.history.state,
            '',
            wizard.url(piece.id, { query: { step: next } }),
        );
    };

    const go = (item: Missing) => {
        const target = sectionOf(item.field);

        if (target !== step) {
            goTo(target);
        }

        goToField(item, () => setMoreOpen(true));
    };

    const publishNow = async () => {
        if (await editor.putOnSite({ quiet: true })) {
            const name =
                (saver.record.values.title || '').trim() || 'The piece';
            router.visit(edit.url(piece.id), {
                onSuccess: () => toast.success(`“${name}” is on the site now.`),
            });
        }
    };

    const links = errorLinks(saver.errors, values);
    const listFirst =
        editor.missing.length > 0 || editor.publishRefusal !== null;
    const missingList = (
        <MissingList
            missing={editor.missing}
            onGo={go}
            refused={editor.publishRefusal}
            also={links}
            alertRef={alertRef}
        />
    );

    return (
        <>
            <Head title={`Add a piece: ${editor.title}`} />
            <WizardTop
                title={
                    values.title.trim()
                        ? `Add a piece: ${values.title.trim()}`
                        : 'Add a piece'
                }
            />

            <StepList current={step} onChoose={goTo} />

            <SaveProblemNotice saver={saver} />

            <form
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();

                    if (at < WIZARD_STEPS.length - 1) {
                        goTo(WIZARD_STEPS[at + 1].id);
                    }
                }}
                className="max-w-3xl"
                data-slot="artwork-wizard"
            >
                {section ? (
                    <section
                        data-section={section.id}
                        aria-labelledby="wizard-step"
                    >
                        <WizardHeading title={section.title} step={step} />
                        <p className="mb-8 text-lg text-muted-foreground">
                            {section.description}
                        </p>
                        <ArtworkSectionFields
                            section={section.id}
                            editor={editor}
                            options={options}
                            limits={limits}
                            moreOpen={moreOpen}
                            onMoreOpenChange={setMoreOpen}
                        />
                    </section>
                ) : (
                    <section
                        data-section="review"
                        aria-labelledby="wizard-step"
                        className="grid gap-8"
                    >
                        <div>
                            <WizardHeading
                                title="Check and finish"
                                step={step}
                            />
                            <p className="text-lg text-muted-foreground">
                                This is the piece as visitors will read it.
                                Anything you left empty is simply not shown.
                            </p>
                        </div>
                        {/* What is missing comes before the picture, so
                            it is the first thing she reads; with nothing
                            missing the piece itself comes first. A refused
                            "Put on the site" is answered in this one box. */}
                        {listFirst && missingList}
                        <PieceReview editor={editor} options={options} />
                        {!listFirst && missingList}
                    </section>
                )}

                {editor.message && editor.publishRefusal === null && (
                    <div
                        ref={alertRef}
                        role="alert"
                        tabIndex={-1}
                        data-slot="artwork-message"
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
                    {at > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            className={TOUCH}
                            onClick={() => goTo(WIZARD_STEPS[at - 1].id)}
                        >
                            <ArrowLeft aria-hidden="true" />
                            Back
                        </Button>
                    )}
                    {step === 'review' ? (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className={TOUCH}
                                disabled={editor.working}
                                onClick={() => void editor.finishLater()}
                            >
                                Save as a draft
                            </Button>
                            <Button
                                type="button"
                                size="lg"
                                className={TOUCH}
                                disabled={editor.working}
                                onClick={() => void publishNow()}
                            >
                                <Globe aria-hidden="true" />
                                Put on the site
                            </Button>
                        </>
                    ) : (
                        <Button type="submit" size="lg" className={TOUCH}>
                            Next: {WIZARD_STEPS[at + 1].title}
                            <ArrowRight aria-hidden="true" />
                        </Button>
                    )}
                </ActionBar>
            </form>

            <RecordSaverDialogs saver={saver} />
        </>
    );
}
