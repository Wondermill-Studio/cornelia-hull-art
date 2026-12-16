import { router } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    Layers,
    Pencil,
    Plus,
    RotateCcw,
    Trash2,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    ConfirmDialog,
    EmptyState,
    Field,
    ItemList,
    ItemListRow,
    showUndoMessage,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    ACTION_NOT_CONFIRMED,
    NOT_CONFIRMED,
    submission,
} from '@/lib/submission';
import {
    cover,
    destroy,
    homePage,
    move,
    restore,
    store,
    update,
} from '@/routes/studio/site-settings/collections';
import { CoverPicture } from '@/components/studio/cover-picture';
import type { CollectionRow, CoverPiece, ShownCollectionRow } from '@/types';
import { CoverPicker } from './cover-picker';

type Props = {
    collections: ShownCollectionRow[];
    removed: CollectionRow[];
    /** The longest a name may be (App\Actions\Studio\ManageCollections). */
    nameLimit: number;
};

/** Visits for this section keep their errors apart from the settings form. */
const ERROR_BAG = 'collections';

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

/** What removing a collection does to its pieces, said before it is done. */
function removalConsequence(collection: CollectionRow): string {
    if (collection.pieces === 0) {
        return 'No pieces are in it. You can bring it back at any time from “Removed collections” below.';
    }

    const them =
        collection.pieces === 1
            ? '1 piece is in it. It stays in your gallery and in your studio, without a collection, until you bring this collection back or give the piece another one.'
            : `${collection.pieces} pieces are in it. They stay in your gallery and in your studio, without a collection, until you bring this collection back or give them another one.`;

    return `${them} Nothing is deleted.`;
}

/**
 * The gallery's collections: the parts of the gallery every piece belongs to
 * one of. Managed as the subjects below them are: each change happens at
 * once, with its own message. Removing one asks first, saying how many
 * pieces are in it and what becomes of them; a removed collection is kept
 * with its pieces and listed under "Removed collections", from where it can
 * always be brought back.
 */
export function CollectionsSection({ collections, removed, nameLimit }: Props) {
    const [newName, setNewName] = useState('');
    const [newSingular, setNewSingular] = useState('');
    const [addErrors, setAddErrors] = useState<Record<string, string>>({});
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [removing, setRemoving] = useState<CollectionRow | null>(null);
    const [busy, setBusy] = useState(false);
    const [announcement, setAnnouncement] = useState('');
    // The button to put the keyboard back on after a collection has moved.
    const [refocus, setRefocus] = useState<string | null>(null);

    useEffect(() => {
        if (refocus === null) {
            return;
        }

        const button = document.querySelector<HTMLButtonElement>(
            `[data-move-collection="${refocus}"]:not(:disabled)`,
        );
        const other = document.querySelector<HTMLButtonElement>(
            `[data-move-collection="${refocus.replace(/:(up|down)$/, (_, d: string) => (d === 'up' ? ':down' : ':up'))}"]:not(:disabled)`,
        );

        (button ?? other)?.focus();
        setRefocus(null);
    }, [refocus, collections]);

    const add = (event: FormEvent) => {
        event.preventDefault();

        const sent = submission();

        router.post(
            store.url(),
            { name: newName, singular: newSingular },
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
                        `“${tidy(newName)}” is added to your collections.`,
                    );
                    setNewName('');
                    setNewSingular('');
                },
            },
        );
    };

    const bringBack = (
        collection: CollectionRow,
        then?: () => void,
        sent = submission(),
    ) =>
        router.post(
            restore.url(collection.id),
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
                        collection.pieces > 0
                            ? `“${collection.name}” is back in your collections, with its pieces.`
                            : `“${collection.name}” is back in your collections.`,
                    );
                    then?.();
                },
            },
        );

    const moveCollection = (
        collection: CollectionRow,
        index: number,
        direction: 'up' | 'down',
        sent = submission(),
    ) =>
        router.post(
            move.url(collection.id),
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
                        `“${collection.name}” moved ${direction}. It is now number ${number} of ${collections.length}.`,
                    );
                    setRefocus(`${collection.id}:${direction}`);
                },
            },
        );

    /** A choice about the home page: kept at once, and said. */
    const keep = (
        url: string,
        data: Record<string, boolean | number | null>,
        done: string,
        sent = submission(),
    ) =>
        router.put(url, data, {
            errorBag: ERROR_BAG,
            headers: sent.headers,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (errors) =>
                toast.error(Object.values(errors)[0] ?? ACTION_NOT_CONFIRMED),
            onSuccess: () =>
                sent.confirmed()
                    ? toast.success(done)
                    : toast.error(ACTION_NOT_CONFIRMED),
        });

    const showOnHomePage = (collection: CollectionRow, shown: boolean) =>
        keep(
            homePage.url(collection.id),
            { shown },
            shown
                ? `“${collection.name}” is shown on the home page.`
                : `“${collection.name}” is not shown on the home page. It is still in your gallery.`,
        );

    const chooseCover = (collection: CollectionRow, piece: CoverPiece | null) =>
        keep(
            cover.url(collection.id),
            { artwork: piece?.id ?? null },
            piece
                ? `“${piece.title}” is the cover of “${collection.name}”.`
                : `“${collection.name}” uses its first piece as its cover.`,
        );

    const remove = (collection: CollectionRow, sent = submission()) =>
        router.delete(destroy.url(collection.id), {
            headers: sent.headers,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                setRemoving(null);
            },
            onSuccess: () =>
                sent.confirmed()
                    ? showUndoMessage({
                          message: `“${collection.name}” was removed from your collections.${
                              collection.pieces > 0
                                  ? ' Its pieces are kept, and are back in it if you undo this.'
                                  : ''
                          }`,
                          onUndo: () => bringBack(collection),
                      })
                    : toast.error(ACTION_NOT_CONFIRMED),
        });

    return (
        <section aria-labelledby="collections-heading" className="space-y-6">
            <div className="space-y-2">
                <h2 id="collections-heading" className="text-2xl font-semibold">
                    Collections
                </h2>
                <p className="max-w-prose text-base text-muted-foreground">
                    The parts of your gallery, such as Stones or Paintings and
                    drawings. Every piece belongs to one. They are shown in this
                    order. Changes to collections happen as soon as you make
                    them. You do not need to press “Save changes”.
                </p>
            </div>

            {collections.length === 0 ? (
                <EmptyState
                    icon={Layers}
                    level={3}
                    title="No collections yet"
                    description="Add one below and you can put your pieces in it."
                />
            ) : (
                <ItemList label="Collections">
                    {collections.map((collection, index) => (
                        <CollectionItem
                            key={collection.id}
                            collection={collection}
                            index={index}
                            count={collections.length}
                            nameLimit={nameLimit}
                            editing={editing === collection.id}
                            busy={busy}
                            onEdit={() => setEditing(collection.id)}
                            onStopEditing={() => setEditing(null)}
                            onMove={(direction) =>
                                moveCollection(collection, index, direction)
                            }
                            onRemove={() => setRemoving(collection)}
                            onShowOnHomePage={(shown) =>
                                showOnHomePage(collection, shown)
                            }
                            onChooseCover={(piece) =>
                                chooseCover(collection, piece)
                            }
                        />
                    ))}
                </ItemList>
            )}

            <p role="status" className="sr-only">
                {announcement}
            </p>

            <form onSubmit={add} className="space-y-4" noValidate>
                <h3 className="text-xl font-semibold">Add a collection</h3>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field
                        label="Name"
                        hint="As visitors will see it, such as Painted furniture."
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
                    <Field
                        label="What one piece is called"
                        hint="Such as Chair. Leave it empty to use the name."
                        error={addErrors.singular}
                        optional
                    >
                        <Input
                            name="singular"
                            value={newSingular}
                            maxLength={nameLimit}
                            autoComplete="off"
                            onChange={(event) =>
                                setNewSingular(event.target.value)
                            }
                        />
                    </Field>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        size="lg"
                        className="text-base"
                        disabled={adding || tidy(newName) === ''}
                    >
                        <Plus aria-hidden="true" />
                        Add collection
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
                                    (collection) =>
                                        String(collection.id) ===
                                        addErrors.restore,
                                );

                                if (earlier) {
                                    bringBack(earlier, () => {
                                        setNewName('');
                                        setNewSingular('');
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
                    <h3 className="text-xl font-semibold">
                        Removed collections
                    </h3>
                    <p className="text-base text-muted-foreground">
                        These are not shown on your gallery. Their pieces are
                        kept, without a collection. Bring one back and it
                        returns with its pieces.
                    </p>
                    <ItemList label="Removed collections">
                        {removed.map((collection) => (
                            <ItemListRow
                                key={collection.id}
                                title={collection.name}
                                meta={pieces(collection.pieces)}
                                aside={
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="text-base"
                                        disabled={busy}
                                        aria-label={`Bring back ${collection.name}`}
                                        onClick={() => bringBack(collection)}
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

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => {
                    if (!open && !busy) {
                        setRemoving(null);
                    }
                }}
                title={removing ? `Remove “${removing.name}”?` : 'Remove it?'}
                description={
                    removing ? removalConsequence(removing) : undefined
                }
                confirmLabel="Remove collection"
                cancelLabel="Keep it"
                processing={busy}
                onConfirm={() => {
                    if (removing) {
                        remove(removing);
                    }
                }}
            />
        </section>
    );
}

type ItemProps = {
    collection: ShownCollectionRow;
    index: number;
    count: number;
    nameLimit: number;
    editing: boolean;
    busy: boolean;
    onEdit: () => void;
    onStopEditing: () => void;
    onMove: (direction: 'up' | 'down') => void;
    onRemove: () => void;
    onShowOnHomePage: (shown: boolean) => void;
    onChooseCover: (piece: CoverPiece | null) => void;
};

/** One collection: its name, what one piece is called and how many are in it. */
function CollectionItem({
    collection,
    index,
    count,
    nameLimit,
    editing,
    busy,
    onEdit,
    onStopEditing,
    onMove,
    onRemove,
    onShowOnHomePage,
    onChooseCover,
}: ItemProps) {
    return (
        <ItemListRow
            title={collection.name}
            meta={
                editing ? undefined : (
                    <>
                        {pieces(collection.pieces)} · one is called “
                        {collection.singular}” · number {index + 1} of {count}
                    </>
                )
            }
        >
            {editing ? (
                <RenameForm
                    collection={collection}
                    nameLimit={nameLimit}
                    onDone={onStopEditing}
                />
            ) : (
                <>
                    <HomePageChoices
                        collection={collection}
                        busy={busy}
                        onShow={onShowOnHomePage}
                        onChooseCover={onChooseCover}
                    />
                    <div className="mt-4 flex flex-wrap items-center gap-2 [&_[data-slot=button]]:text-base">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy || index === 0}
                            data-move-collection={`${collection.id}:up`}
                            aria-label={`Move up: ${collection.name}`}
                            onClick={() => onMove('up')}
                        >
                            <ArrowUp aria-hidden="true" />
                            Move up
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy || index === count - 1}
                            data-move-collection={`${collection.id}:down`}
                            aria-label={`Move down: ${collection.name}`}
                            onClick={() => onMove('down')}
                        >
                            <ArrowDown aria-hidden="true" />
                            Move down
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            aria-label={`Rename ${collection.name}`}
                            onClick={onEdit}
                        >
                            <Pencil aria-hidden="true" />
                            Rename
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            aria-label={`Remove ${collection.name}`}
                            onClick={onRemove}
                        >
                            <Trash2 aria-hidden="true" />
                            Remove…
                        </Button>
                    </div>
                </>
            )}
        </ItemListRow>
    );
}

/**
 * What the home page makes of the collection: whether it is there at all,
 * and the piece whose picture stands for it. Neither touches the gallery.
 */
function HomePageChoices({
    collection,
    busy,
    onShow,
    onChooseCover,
}: {
    collection: ShownCollectionRow;
    busy: boolean;
    onShow: (shown: boolean) => void;
    onChooseCover: (piece: CoverPiece | null) => void;
}) {
    const { cover: now, asleep } = collection;

    return (
        <div
            role="group"
            aria-label={`${collection.name} on the home page`}
            className="mt-3 space-y-3"
        >
            <label className="flex min-h-11 w-fit cursor-pointer items-center gap-3 rounded-sm text-base has-[:disabled]:cursor-default has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring">
                <input
                    type="checkbox"
                    checked={collection.onHomePage}
                    // Not `disabled`, which would drop the focus.
                    aria-disabled={busy || undefined}
                    onChange={(event) => {
                        if (!busy) {
                            onShow(event.target.checked);
                        }
                    }}
                    className="size-5 shrink-0 accent-primary"
                />
                <span className="font-medium">Show on home page</span>
            </label>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-3 [&_[data-slot=button]]:text-base">
                <div
                    data-slot="collection-cover"
                    className="flex min-w-0 flex-[1_1_14rem] items-center gap-3"
                >
                    <CoverPicture piece={now} className="size-16" />
                    <div className="min-w-0 text-base">
                        <p className="break-words">
                            {now ? (
                                <>
                                    Cover:{' '}
                                    <span className="font-medium">
                                        {now.title}
                                    </span>
                                </>
                            ) : (
                                'No cover yet'
                            )}
                        </p>
                        <p className="text-muted-foreground">
                            {asleep
                                ? `You chose “${asleep.title}”, which ${asleep.reason}. ${now ? 'The first piece is used meanwhile.' : 'No other piece can be shown.'}`
                                : now?.chosen
                                  ? 'The chosen cover.'
                                  : now
                                    ? 'None is chosen: the first piece in the gallery’s order.'
                                    : 'It is on the home page once one of its pieces is on the site.'}
                        </p>
                    </div>
                </div>
                {(now || asleep) && (
                    <CoverPicker
                        collection={collection}
                        busy={busy}
                        onChoose={onChooseCover}
                    />
                )}
            </div>
        </div>
    );
}

/** The two name fields that replace a collection's row while she renames it. */
function RenameForm({
    collection,
    nameLimit,
    onDone,
}: {
    collection: CollectionRow;
    nameLimit: number;
    onDone: () => void;
}) {
    const [name, setName] = useState(collection.name);
    const [singular, setSingular] = useState(collection.singular);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const input = useRef<HTMLInputElement>(null);

    useEffect(() => input.current?.focus(), []);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const sent = submission();

        router.put(
            update.url(collection.id),
            { name, singular },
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

                    toast.success(
                        tidy(name) === collection.name
                            ? `“${collection.name}” is changed.`
                            : `Renamed to “${tidy(name)}”.`,
                    );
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
            <div className="grid gap-4 sm:grid-cols-2">
                <Field
                    label={`New name for ${collection.name}`}
                    hint="Its place in your gallery’s address stays the same."
                    error={errors.name}
                >
                    <Input
                        ref={input}
                        name="name"
                        value={name}
                        maxLength={nameLimit}
                        autoComplete="off"
                        onChange={(event) => setName(event.target.value)}
                    />
                </Field>
                <Field
                    label="What one piece is called"
                    hint="Leave it empty to use the name."
                    error={errors.singular}
                    optional
                >
                    <Input
                        name="singular"
                        value={singular}
                        maxLength={nameLimit}
                        autoComplete="off"
                        onChange={(event) => setSingular(event.target.value)}
                    />
                </Field>
            </div>
            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                <Button type="submit" disabled={saving || tidy(name) === ''}>
                    Save
                </Button>
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}
