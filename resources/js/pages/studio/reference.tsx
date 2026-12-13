import { Head } from '@inertiajs/react';
import { Palette, Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import {
    ActionBar,
    ConfirmDialog,
    EmptyState,
    Field,
    ItemList,
    ItemListRow,
    PageHeader,
    SaveState,
    PieceFlag,
    saveStatusLabels,
    showUndoMessage,
    StatusLabel,
    UndoMessage,
} from '@/components/studio';
import type { SaveStatus } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/**
 * /studio/reference (not in production): every shared studio part in each
 * of its states, for review and the browser tests. Add a section here when
 * you add a part to resources/js/components/studio.
 */
export default function Reference() {
    const [status, setStatus] = useState<SaveStatus>('saved');
    const [lastAction, setLastAction] = useState('Nothing yet.');

    const pretendToSave = () => {
        setStatus('saving');
        window.setTimeout(() => setStatus('saved'), 1200);
    };

    const pretendToTrash = () =>
        showUndoMessage({
            message: 'The sample piece was moved to the trash.',
            onUndo: () => setLastAction('Undo was chosen.'),
        });

    return (
        <>
            <Head title="Studio parts" />

            <PageHeader
                title="Studio parts"
                description="Every shared part of the studio in each of its states, for checking how they look and behave. Nothing here changes anything."
            />

            <div className="space-y-14">
                <Section id="page-header" title="Page header">
                    <Demo>
                        <PageHeader
                            level={2}
                            title="Artwork"
                            description="A title, a short description and, if the screen has one, its main action on the right."
                            action={
                                <Button size="lg">
                                    <Plus aria-hidden="true" />
                                    Add a piece
                                </Button>
                            }
                            className="mb-0"
                        />
                    </Demo>
                </Section>

                <Section id="fields" title="Fields">
                    <Demo className="grid max-w-xl gap-8">
                        <Field
                            label="Title"
                            hint="As it should appear on the site."
                        >
                            <Input
                                name="sample-title"
                                defaultValue="Two herons"
                            />
                        </Field>
                        <Field label="Year" optional>
                            <Input name="sample-year" inputMode="numeric" />
                        </Field>
                        <Field label="Email address" required>
                            <Input name="sample-email" type="email" />
                        </Field>
                        <Field
                            label="Price"
                            hint="In dollars, without the $ sign."
                            error="The price must be a number, such as 120."
                        >
                            <Input
                                name="sample-price"
                                defaultValue="about 120"
                            />
                        </Field>
                    </Demo>
                </Section>

                <Section id="save-state" title="Save state">
                    <Demo className="grid gap-5">
                        <SaveState status="saved" />
                        <SaveState status="saving" />
                        <SaveState status="unsaved" />
                        <SaveState
                            status="unsaved"
                            detail="Trying again…"
                            onRetry={() => undefined}
                        />
                        <SaveState status="failed" onRetry={() => undefined} />
                    </Demo>
                    <p className="text-base">
                        Change the state shown in the bar at the bottom of this
                        page:
                    </p>
                    <div className="flex flex-wrap gap-3">
                        {(Object.keys(saveStatusLabels) as SaveStatus[]).map(
                            (value) => (
                                <Button
                                    key={value}
                                    type="button"
                                    variant="outline"
                                    aria-pressed={status === value}
                                    onClick={() => setStatus(value)}
                                >
                                    Show “{saveStatusLabels[value]}”
                                </Button>
                            ),
                        )}
                    </div>
                </Section>

                <Section id="status-labels" title="Status labels">
                    <Demo className="flex flex-wrap gap-3">
                        <StatusLabel status="draft" label="Draft" />
                        <StatusLabel status="published" label="On the site" />
                        <StatusLabel status="archived" label="Hidden" />
                    </Demo>
                </Section>

                <Section id="piece-flags" title="Piece flags">
                    <Demo className="flex flex-wrap gap-3">
                        <PieceFlag kind="featured" />
                        <PieceFlag kind="turn-it-over" />
                    </Demo>
                </Section>

                <Section id="lists" title="Lists">
                    <ItemList label="Sample pieces">
                        <ItemListRow
                            title="Two herons"
                            meta="Changed 3 days ago"
                            aside={
                                <StatusLabel
                                    status="published"
                                    label="On the site"
                                />
                            }
                        />
                        <ItemListRow
                            title="Untitled piece"
                            placeholderTitle
                            meta="Changed 5 hours ago"
                            aside={<StatusLabel status="draft" label="Draft" />}
                        />
                    </ItemList>
                </Section>

                <Section id="empty-state" title="Empty state">
                    <EmptyState
                        level={3}
                        icon={Palette}
                        title="No pieces yet"
                        description="When you add a piece, it will be listed here."
                    />
                </Section>

                <Section id="confirm" title="Asking before an action">
                    <div className="flex flex-wrap gap-3">
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="lg"
                                >
                                    Move to trash…
                                </Button>
                            }
                            title="Move this piece to the trash?"
                            description="It comes off the site straight away. You can bring it back from Trash at any time."
                            confirmLabel="Move to trash"
                            onConfirm={pretendToTrash}
                        />
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="lg"
                                >
                                    Sign out everywhere…
                                </Button>
                            }
                            title="Sign out on every other device?"
                            description="You stay signed in here. Anywhere else, you will need your password again."
                            confirmLabel="Sign out everywhere"
                            tone="destructive"
                            onConfirm={() =>
                                setLastAction(
                                    'Signed out everywhere (not really).',
                                )
                            }
                        />
                    </div>
                </Section>

                <Section id="undo" title="Undo message">
                    <div className="max-w-md">
                        <UndoMessage
                            message="The sample piece was moved to the trash."
                            onUndo={() => setLastAction('Undo was chosen.')}
                            onClose={() => undefined}
                        />
                    </div>
                    <div className="flex flex-wrap items-center gap-4">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={pretendToTrash}
                        >
                            Show an undo message
                        </Button>
                        <p className="text-base" data-test="last-action">
                            Last choice: {lastAction}
                        </p>
                    </div>
                </Section>
            </div>

            <ActionBar
                status={<SaveState status={status} onRetry={pretendToSave} />}
            >
                <Button type="button" size="lg" onClick={pretendToSave}>
                    Save
                </Button>
            </ActionBar>
        </>
    );
}

function Section({
    id,
    title,
    children,
}: {
    id: string;
    title: string;
    children: ReactNode;
}) {
    return (
        <section aria-labelledby={id} className="space-y-4">
            <h2 id={id} className="text-2xl font-semibold">
                {title}
            </h2>
            {children}
        </section>
    );
}

function Demo({
    className,
    children,
}: {
    className?: string;
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'rounded-xl border border-dashed border-border p-6',
                className,
            )}
        >
            {children}
        </div>
    );
}
