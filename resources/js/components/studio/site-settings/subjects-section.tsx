import { router } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    Pencil,
    Plus,
    RotateCcw,
    Tags,
    Trash2,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    EmptyState,
    Field,
    ItemList,
    ItemListRow,
    showUndoMessage,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    destroy,
    move,
    restore,
    store,
    update,
} from '@/routes/studio/site-settings/subjects';
import {
    ACTION_NOT_CONFIRMED,
    NOT_CONFIRMED,
    submission,
} from '@/lib/submission';
import type { SubjectRow } from '@/types';

type Props = {
    subjects: SubjectRow[];
    removed: SubjectRow[];
    /** The longest a subject's name may be (App\Actions\Studio\ManageSubjects). */
    nameLimit: number;
};

/** Visits for this section keep their errors apart from the settings form. */
const ERROR_BAG = 'subjects';

function pieces(count: number): string {
    if (count === 0) {
        return 'No pieces yet';
    }

    return count === 1 ? '1 piece' : `${count} pieces`;
}

/** What she typed, tidied the way the server tidies it. */
function tidy(name: string): string {
    return name.replace(/\s+/g, ' ').trim();
}

/**
 * The gallery's subjects: the tags visitors filter by. Each change happens at
 * once, with its own message, and removing one can be undone. A removed
 * subject is kept (its pieces keep the tag) and listed under "Removed
 * subjects", from where it can always be brought back.
 */
export function SubjectsSection({ subjects, removed, nameLimit }: Props) {
    const [newName, setNewName] = useState('');
    const [addErrors, setAddErrors] = useState<Record<string, string>>({});
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [busy, setBusy] = useState(false);
    const [announcement, setAnnouncement] = useState('');
    // The button to put the keyboard back on after a subject has moved.
    const [refocus, setRefocus] = useState<string | null>(null);

    useEffect(() => {
        if (refocus === null) {
            return;
        }

        const button = document.querySelector<HTMLButtonElement>(
            `[data-move="${refocus}"]:not(:disabled)`,
        );
        const other = document.querySelector<HTMLButtonElement>(
            `[data-move="${refocus.replace(/:(up|down)$/, (_, d: string) => (d === 'up' ? ':down' : ':up'))}"]:not(:disabled)`,
        );

        (button ?? other)?.focus();
        setRefocus(null);
    }, [refocus, subjects]);

    const add = (event: FormEvent) => {
        event.preventDefault();

        const sent = submission();

        router.post(
            store.url(),
            { name: newName },
            {
                errorBag: ERROR_BAG,
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => {
                    setAdding(true);
                    setAddErrors({});
                },
                onFinish: () => setAdding(false),
                onError: setAddErrors,
                onSuccess: () => {
                    if (!sent.confirmed()) {
                        toast.error(NOT_CONFIRMED);

                        return;
                    }

                    toast.success(
                        `“${tidy(newName)}” is added to your subjects.`,
                    );
                    setNewName('');
                },
            },
        );
    };

    const bringBack = (
        subject: SubjectRow,
        then?: () => void,
        sent = submission(),
    ) =>
        router.post(
            restore.url(subject.id),
            {},
            {
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    if (!sent.confirmed()) {
                        toast.error(ACTION_NOT_CONFIRMED);

                        return;
                    }

                    toast.success(
                        `“${subject.name}” is back in your subjects.`,
                    );
                    then?.();
                },
            },
        );

    const moveSubject = (
        subject: SubjectRow,
        index: number,
        direction: 'up' | 'down',
        sent = submission(),
    ) =>
        router.post(
            move.url(subject.id),
            { direction },
            {
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    if (!sent.confirmed()) {
                        toast.error(ACTION_NOT_CONFIRMED);

                        return;
                    }

                    const number = direction === 'up' ? index : index + 2;

                    setAnnouncement(
                        `“${subject.name}” moved ${direction}. It is now number ${number} of ${subjects.length}.`,
                    );
                    setRefocus(`${subject.id}:${direction}`);
                },
            },
        );

    const remove = (subject: SubjectRow, sent = submission()) =>
        router.delete(destroy.url(subject.id), {
            headers: sent.headers,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onSuccess: () =>
                sent.confirmed()
                    ? showUndoMessage({
                          message: `“${subject.name}” was removed from your subjects.${
                              subject.pieces > 0
                                  ? ' The pieces that use it keep it, and it comes back if you undo this.'
                                  : ''
                          }`,
                          onUndo: () => bringBack(subject),
                      })
                    : toast.error(ACTION_NOT_CONFIRMED),
        });

    return (
        <section aria-labelledby="subjects-heading" className="space-y-6">
            <div className="space-y-2">
                <h2 id="subjects-heading" className="text-2xl font-semibold">
                    Subjects
                </h2>
                <p className="max-w-prose text-base text-muted-foreground">
                    The words visitors use to filter your gallery, such as
                    Landscapes or Wildlife. Changes to subjects happen as soon
                    as you make them. You do not need to press “Save changes”.
                </p>
            </div>

            {subjects.length === 0 ? (
                <EmptyState
                    icon={Tags}
                    level={3}
                    title="No subjects yet"
                    description="Add one below and you can tick it for your pieces."
                />
            ) : (
                <ItemList label="Subjects">
                    {subjects.map((subject, index) => (
                        <SubjectItem
                            key={subject.id}
                            subject={subject}
                            index={index}
                            count={subjects.length}
                            nameLimit={nameLimit}
                            editing={editing === subject.id}
                            busy={busy}
                            onEdit={() => setEditing(subject.id)}
                            onStopEditing={() => setEditing(null)}
                            onMove={(direction) =>
                                moveSubject(subject, index, direction)
                            }
                            onRemove={() => remove(subject)}
                        />
                    ))}
                </ItemList>
            )}

            <p role="status" className="sr-only">
                {announcement}
            </p>

            <form onSubmit={add} className="space-y-3" noValidate>
                <Field
                    label="Add a subject"
                    hint="Type a name, such as Birds, and press Add subject."
                    error={addErrors.name}
                >
                    <Input
                        name="name"
                        value={newName}
                        maxLength={nameLimit}
                        autoComplete="off"
                        onChange={(event) => setNewName(event.target.value)}
                    />
                </Field>
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        size="lg"
                        className="text-base"
                        disabled={adding || tidy(newName) === ''}
                    >
                        <Plus aria-hidden="true" />
                        Add subject
                    </Button>
                    {addErrors.restore && (
                        <Button
                            type="button"
                            size="lg"
                            variant="outline"
                            className="text-base"
                            disabled={busy}
                            onClick={() => {
                                const earlier = removed.find(
                                    (subject) =>
                                        String(subject.id) ===
                                        addErrors.restore,
                                );

                                if (earlier) {
                                    bringBack(earlier, () => {
                                        setNewName('');
                                        setAddErrors({});
                                    });
                                }
                            }}
                        >
                            <RotateCcw aria-hidden="true" />
                            Bring it back
                        </Button>
                    )}
                </div>
            </form>

            {removed.length > 0 && (
                <div className="space-y-3">
                    <h3 className="text-xl font-semibold">Removed subjects</h3>
                    <p className="text-base text-muted-foreground">
                        These are not shown on your gallery. Bring one back and
                        it returns with its pieces.
                    </p>
                    <ItemList label="Removed subjects">
                        {removed.map((subject) => (
                            <ItemListRow
                                key={subject.id}
                                title={subject.name}
                                meta={pieces(subject.pieces)}
                                aside={
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="text-base"
                                        disabled={busy}
                                        aria-label={`Bring back ${subject.name}`}
                                        onClick={() => bringBack(subject)}
                                    >
                                        <RotateCcw aria-hidden="true" />
                                        Bring back
                                    </Button>
                                }
                            />
                        ))}
                    </ItemList>
                </div>
            )}
        </section>
    );
}

type ItemProps = {
    subject: SubjectRow;
    index: number;
    count: number;
    nameLimit: number;
    editing: boolean;
    busy: boolean;
    onEdit: () => void;
    onStopEditing: () => void;
    onMove: (direction: 'up' | 'down') => void;
    onRemove: () => void;
};

/** One subject: its name and how many pieces use it, with its actions. */
function SubjectItem({
    subject,
    index,
    count,
    nameLimit,
    editing,
    busy,
    onEdit,
    onStopEditing,
    onMove,
    onRemove,
}: ItemProps) {
    return (
        <ItemListRow
            title={subject.name}
            meta={
                editing ? undefined : (
                    <>
                        {pieces(subject.pieces)} · number {index + 1} of {count}
                    </>
                )
            }
        >
            {editing ? (
                <RenameForm
                    subject={subject}
                    nameLimit={nameLimit}
                    onDone={onStopEditing}
                />
            ) : (
                <div className="mt-3 flex flex-wrap items-center gap-2 [&_[data-slot=button]]:text-base">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy || index === 0}
                        data-move={`${subject.id}:up`}
                        aria-label={`Move up: ${subject.name}`}
                        onClick={() => onMove('up')}
                    >
                        <ArrowUp aria-hidden="true" />
                        Move up
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy || index === count - 1}
                        data-move={`${subject.id}:down`}
                        aria-label={`Move down: ${subject.name}`}
                        onClick={() => onMove('down')}
                    >
                        <ArrowDown aria-hidden="true" />
                        Move down
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        aria-label={`Rename ${subject.name}`}
                        onClick={onEdit}
                    >
                        <Pencil aria-hidden="true" />
                        Rename
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        aria-label={`Remove ${subject.name}`}
                        onClick={onRemove}
                    >
                        <Trash2 aria-hidden="true" />
                        Remove
                    </Button>
                </div>
            )}
        </ItemListRow>
    );
}

/** The name field that replaces a subject's row while she renames it. */
function RenameForm({
    subject,
    nameLimit,
    onDone,
}: {
    subject: SubjectRow;
    nameLimit: number;
    onDone: () => void;
}) {
    const [name, setName] = useState(subject.name);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const input = useRef<HTMLInputElement>(null);

    useEffect(() => input.current?.focus(), []);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const sent = submission();

        router.put(
            update.url(subject.id),
            { name },
            {
                errorBag: ERROR_BAG,
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => {
                    setSaving(true);
                    setErrors({});
                },
                onFinish: () => setSaving(false),
                onError: setErrors,
                onSuccess: () => {
                    if (!sent.confirmed()) {
                        toast.error(NOT_CONFIRMED);

                        return;
                    }

                    toast.success(`Renamed to “${tidy(name)}”.`);
                    onDone();
                },
            },
        );
    };

    return (
        <form
            onSubmit={submit}
            noValidate
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    onDone();
                }
            }}
            className="mt-3 space-y-3"
        >
            <Field label={`New name for ${subject.name}`} error={errors.name}>
                <Input
                    ref={input}
                    name="name"
                    value={name}
                    maxLength={nameLimit}
                    autoComplete="off"
                    onChange={(event) => setName(event.target.value)}
                />
            </Field>
            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                <Button type="submit" disabled={saving || tidy(name) === ''}>
                    Save name
                </Button>
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}
