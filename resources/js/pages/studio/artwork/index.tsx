import { Head, Link, router } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    DollarSign,
    Eye,
    ImageIcon,
    Layers,
    Palette,
    Plus,
    RotateCcw,
    Search,
    Tag,
    Trash2,
    X,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { toast } from 'sonner';
import { FilterMenu } from '@/components/filter-menu';
import type { FilterMenuOption } from '@/components/filter-menu';
import {
    EmptyState,
    PageHeader,
    PieceFlag,
    StatusLabel,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useNearViewport } from '@/hooks/use-near-viewport';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import { cn } from '@/lib/utils';
import { create, edit, index, restore } from '@/routes/studio/artwork';
import type { ArtworkListRow } from '@/types';

type State = 'all' | 'draft' | 'published' | 'archived' | 'trash';

type Filters = {
    state: State;
    /** A collection's address (slug), as the gallery names it; null for all. */
    collection: string | null;
    subject: string | null;
    purchase: 'all' | 'for-sale' | 'prints';
    search: string;
};

/** One choice of a filter, counted within the other filters. */
type Choice = { value: string; label: string; count: number };

type Props = {
    pieces: ArtworkListRow[];
    paging: {
        from: number | null;
        to: number | null;
        total: number;
        page: number;
        lastPage: number;
        previousUrl: string | null;
        nextUrl: string | null;
    };
    filters: Filters;
    /** How many pieces each status would show, within the other filters. */
    counts: Record<State, number>;
    choices: { collections: Choice[]; subjects: Choice[]; purchase: Choice[] };
    /** Whether the studio has any piece at all, the trash included. */
    hasPieces: boolean;
    /** How many pieces are in the Trash, whatever the filters. */
    trashCount: number;
};

const STATES: { state: State; label: string }[] = [
    { state: 'all', label: 'All' },
    { state: 'draft', label: 'Drafts' },
    { state: 'published', label: 'On the site' },
    { state: 'archived', label: 'Hidden' },
    { state: 'trash', label: 'Trash' },
];

const NO_FILTERS: Filters = {
    state: 'all',
    collection: null,
    subject: null,
    purchase: 'all',
    search: '',
};

const TOUCH = 'min-h-11 text-base';

/** The studio's touch size for the filter buttons (44px), over FilterMenu's compact one. */
const FILTER = 'min-h-11 min-w-11 text-base';

/**
 * The list's address with these filters: each named as the gallery names
 * it, "all" left out, and always from the first page.
 */
function listUrl(filters: Filters): string {
    const search = filters.search.trim();

    return index.url({
        query: {
            ...(filters.state !== 'all' ? { state: filters.state } : {}),
            ...(filters.collection ? { collection: filters.collection } : {}),
            ...(filters.subject ? { subject: filters.subject } : {}),
            ...(filters.purchase !== 'all'
                ? { purchase: filters.purchase }
                : {}),
            ...(search ? { search } : {}),
        },
    });
}

/**
 * Every piece, in the site's order, with its cover, collection and whether
 * it is for sale. Find one by its title, and narrow the list with four small
 * menus, the gallery's own (FilterMenu) in the studio's size: by status
 * (drafts, on the site, hidden, or the Trash, where each can be restored),
 * by collection, by subject, and by what can be bought. They combine with
 * each other and with the search. "Add a piece" opens the wizard.
 */
export default function ArtworkIndex({
    pieces,
    paging,
    filters,
    counts,
    choices,
    hasPieces,
    trashCount,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [restoring, setRestoring] = useState<number | null>(null);
    const inTrash = filters.state === 'trash';
    const narrowed =
        filters.collection !== null ||
        filters.subject !== null ||
        filters.purchase !== 'all';
    const filtered = narrowed || filters.state !== 'all';

    const visit = (next: Partial<Filters>) =>
        router.get(
            listUrl({ ...filters, ...next }),
            {},
            { preserveState: true, replace: true },
        );

    const find = (event: FormEvent) => {
        event.preventDefault();
        visit({ search });
    };

    const clearAll = () => {
        setSearch('');
        visit(NO_FILTERS);
    };

    const statusOptions: FilterMenuOption[] = STATES.map(
        ({ state, label }) => ({
            value: state,
            label,
            count: counts[state],
            href: listUrl({ ...filters, state }),
        }),
    );
    const optionsOf = (
        list: Choice[],
        change: (value: string | null) => Partial<Filters>,
    ): FilterMenuOption[] =>
        list.map((choice) => ({
            ...choice,
            href: listUrl({
                ...filters,
                ...change(choice.value === 'all' ? null : choice.value),
            }),
        }));

    const restorePiece = (piece: ArtworkListRow) => {
        const sent = submission();

        router.post(
            restore.url(piece.id),
            {},
            {
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => setRestoring(piece.id),
                onFinish: () => setRestoring(null),
                onSuccess: () => {
                    if (sent.confirmed()) {
                        toast.success(
                            piece.status === 'published'
                                ? `“${piece.title}” is back, and on the site again.`
                                : `“${piece.title}” is back with your pieces.`,
                        );
                    } else {
                        toast.error(ACTION_NOT_CONFIRMED);
                    }
                },
            },
        );
    };

    return (
        <>
            <Head title={inTrash ? 'Trash: artwork' : 'Artwork'} />

            <PageHeader
                title="Artwork"
                description="All your pieces, in the order the site shows them. Only pieces marked “On the site” can be seen by visitors."
                action={
                    <Button asChild size="lg" className={TOUCH}>
                        <Link href={create()}>
                            <Plus aria-hidden="true" />
                            Add a piece
                        </Link>
                    </Button>
                }
            />

            <form
                role="search"
                onSubmit={find}
                className="mb-6 flex max-w-2xl flex-wrap items-end gap-3"
            >
                <div className="grid min-w-0 flex-1 basis-64 gap-2">
                    <label
                        htmlFor="artwork-search"
                        className="text-base leading-snug font-semibold"
                    >
                        Find a piece by its title
                    </label>
                    <Input
                        id="artwork-search"
                        type="search"
                        value={search}
                        autoComplete="off"
                        className="h-11 md:text-base"
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </div>
                <Button type="submit" size="lg" className={TOUCH}>
                    <Search aria-hidden="true" />
                    Find
                </Button>
                {filters.search !== '' && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="lg"
                        className={TOUCH}
                        onClick={() => {
                            setSearch('');
                            visit({ search: '' });
                        }}
                    >
                        Clear
                    </Button>
                )}
            </form>

            <div
                role="group"
                aria-label="Show"
                data-slot="artwork-filters"
                className="mb-6 flex flex-wrap items-center gap-2"
            >
                <FilterMenu
                    size="studio"
                    className={FILTER}
                    label="Status"
                    icon={inTrash ? Trash2 : Eye}
                    options={statusOptions}
                    value={filters.state}
                />
                <FilterMenu
                    size="studio"
                    className={FILTER}
                    label="Collection"
                    icon={Layers}
                    options={optionsOf(choices.collections, (collection) => ({
                        collection,
                    }))}
                    value={filters.collection ?? 'all'}
                />
                <FilterMenu
                    size="studio"
                    className={FILTER}
                    label="Subject"
                    icon={Tag}
                    options={optionsOf(choices.subjects, (subject) => ({
                        subject,
                    }))}
                    value={filters.subject ?? 'all'}
                />
                <FilterMenu
                    size="studio"
                    className={FILTER}
                    label="Purchasing"
                    icon={DollarSign}
                    options={optionsOf(choices.purchase, (purchase) => ({
                        purchase: (purchase ?? 'all') as Filters['purchase'],
                    }))}
                    value={filters.purchase}
                />
                {filtered && (
                    <Button asChild variant="ghost" className={TOUCH}>
                        <Link
                            href={listUrl({
                                ...NO_FILTERS,
                                search: filters.search,
                            })}
                        >
                            <X aria-hidden="true" />
                            Clear filters
                        </Link>
                    </Button>
                )}
            </div>

            {inTrash && (
                <p
                    data-slot="trash-note"
                    className="mb-6 max-w-prose text-base text-muted-foreground"
                >
                    This is the Trash. Pieces you moved here are not on your
                    site and are not in your other lists. Restore puts a piece
                    back just as it was.
                </p>
            )}

            {pieces.length === 0 ? (
                !hasPieces ? (
                    <EmptyState
                        icon={Palette}
                        title="No pieces yet"
                        description="When you add a piece, it will be listed here."
                        action={
                            <Button asChild size="lg" className={TOUCH}>
                                <Link href={create()}>
                                    <Plus aria-hidden="true" />
                                    Add a piece
                                </Link>
                            </Button>
                        }
                    />
                ) : inTrash && !narrowed && filters.search === '' ? (
                    <EmptyState
                        icon={Trash2}
                        title="The trash is empty"
                        description="Pieces you move to the trash wait here until you want them back."
                    />
                ) : (
                    <EmptyState
                        icon={Search}
                        title="Nothing matches"
                        description={emptyReason(filters, filtered, inTrash)}
                        action={
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className={TOUCH}
                                onClick={clearAll}
                            >
                                {filtered
                                    ? 'Clear filters and show all pieces'
                                    : 'Show all pieces'}
                            </Button>
                        }
                    />
                )
            ) : (
                <>
                    <p
                        className="mb-3 text-base text-muted-foreground"
                        data-slot="artwork-count"
                    >
                        {paging.total === 1
                            ? '1 piece'
                            : paging.lastPage > 1
                              ? `${paging.from} to ${paging.to} of ${paging.total} pieces`
                              : `${paging.total} pieces`}
                    </p>

                    <ul
                        aria-label={inTrash ? 'Pieces in the trash' : 'Pieces'}
                        data-slot="item-list"
                        className="divide-y divide-border rounded-xl border border-border bg-card text-card-foreground"
                    >
                        {pieces.map((piece) => (
                            <PieceRow
                                key={piece.id}
                                piece={piece}
                                restoring={restoring}
                                onRestore={() => restorePiece(piece)}
                            />
                        ))}
                    </ul>

                    {paging.lastPage > 1 && (
                        <nav
                            aria-label="More pieces"
                            className="mt-6 flex flex-wrap items-center justify-between gap-4"
                        >
                            <p className="text-base text-muted-foreground">
                                Page {paging.page} of {paging.lastPage}
                            </p>
                            <div className="flex flex-wrap gap-3">
                                {paging.previousUrl && (
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="lg"
                                        className={TOUCH}
                                    >
                                        <Link href={paging.previousUrl}>
                                            <ChevronLeft aria-hidden="true" />
                                            Previous page
                                        </Link>
                                    </Button>
                                )}
                                {paging.nextUrl && (
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="lg"
                                        className={TOUCH}
                                    >
                                        <Link href={paging.nextUrl}>
                                            Next page
                                            <ChevronRight aria-hidden="true" />
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        </nav>
                    )}
                </>
            )}

            {/* The Trash by name, as under Pages and Made to order: in
                the Status menu alone it is one entry behind an icon. */}
            {hasPieces && !inTrash && (
                <p className="mt-4">
                    <Link
                        href={listUrl({ ...NO_FILTERS, state: 'trash' })}
                        data-test="artwork-trash-link"
                        className="inline-flex min-h-11 items-center gap-2 rounded-sm text-base font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <Trash2 aria-hidden="true" className="size-5" />
                        {trashCount === 0
                            ? 'Trash (empty)'
                            : trashCount === 1
                              ? 'Trash (1 piece)'
                              : `Trash (${trashCount} pieces)`}
                    </Link>
                </p>
            )}
        </>
    );
}

/** Why the list is empty, in the words of what was asked for. */
function emptyReason(
    filters: Filters,
    filtered: boolean,
    inTrash: boolean,
): string {
    const where = inTrash ? 'in the trash' : 'here';

    if (filters.search && filtered) {
        return `No piece ${where} has “${filters.search}” in its title and fits the filters you chose.`;
    }

    if (filters.search) {
        return `No piece ${where} has “${filters.search}” in its title.`;
    }

    return inTrash
        ? 'No piece in the trash fits the filters you chose.'
        : 'No piece fits the filters you chose.';
}

function PieceRow({
    piece,
    restoring,
    onRestore,
}: {
    piece: ArtworkListRow;
    restoring: number | null;
    onRestore: () => void;
}) {
    const details = [piece.collection, piece.availability, piece.price].filter(
        (detail): detail is string => Boolean(detail),
    );
    const titleClass = cn(
        'text-lg font-semibold break-words',
        !piece.hasTitle && 'font-medium text-muted-foreground italic',
    );
    // Asked for only once the row is near the screen (useNearViewport).
    const [coverBox, coverNear] = useNearViewport<HTMLDivElement>();

    return (
        <li
            data-slot="item-list-row"
            data-piece-id={piece.id}
            className={cn(
                'relative flex min-h-24 flex-wrap items-center gap-x-5 gap-y-3 px-5 py-4',
                !piece.trashed && 'focus-within:bg-accent hover:bg-accent',
            )}
        >
            <div
                ref={coverBox}
                className="flex h-16 w-20 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted"
            >
                {piece.cover ? (
                    coverNear && (
                        <img
                            src={piece.cover.url}
                            alt=""
                            width={piece.cover.width}
                            height={piece.cover.height}
                            loading="lazy"
                            decoding="async"
                            className="block h-auto max-h-full w-auto max-w-full object-contain"
                        />
                    )
                ) : (
                    <ImageIcon
                        aria-hidden="true"
                        className="size-6 text-muted-foreground"
                    />
                )}
            </div>

            <div className="min-w-0 flex-1 basis-48">
                {piece.trashed ? (
                    <p className={titleClass}>{piece.title}</p>
                ) : (
                    <Link
                        href={edit.url(piece.id)}
                        className={cn(
                            titleClass,
                            'rounded-sm outline-none after:absolute after:inset-0 focus-visible:ring-[3px] focus-visible:ring-ring',
                        )}
                    >
                        {piece.title}
                    </Link>
                )}
                {details.length > 0 && (
                    <p className="text-base">{details.join(' · ')}</p>
                )}
                <p className="text-base text-muted-foreground">
                    {piece.trashed
                        ? piece.trashedAgo && (
                              <>
                                  Moved to the trash{' '}
                                  <time dateTime={piece.trashedAt ?? undefined}>
                                      {piece.trashedAgo}
                                  </time>
                                  {piece.status === 'published' &&
                                      '. Restoring it puts it back on the site.'}
                              </>
                          )
                        : piece.changedAgo && (
                              <>
                                  Changed{' '}
                                  <time dateTime={piece.changedAt ?? undefined}>
                                      {piece.changedAgo}
                                  </time>
                              </>
                          )}
                </p>
            </div>

            <div className="relative flex shrink-0 flex-wrap items-center justify-end gap-2">
                {/* What she chose for it on the home page, where it is
                    shown only while the piece is on the site. */}
                {!piece.trashed && piece.featured && (
                    <PieceFlag kind="featured" />
                )}
                {!piece.trashed && piece.turnItOver && (
                    <PieceFlag kind="turn-it-over" />
                )}
                {piece.trashed ? (
                    <Button
                        type="button"
                        variant="outline"
                        className={TOUCH}
                        disabled={restoring !== null}
                        aria-label={`Restore ${piece.title}`}
                        onClick={onRestore}
                    >
                        <RotateCcw aria-hidden="true" />
                        Restore
                    </Button>
                ) : (
                    <StatusLabel
                        status={piece.status}
                        label={piece.statusLabel}
                    />
                )}
            </div>
        </li>
    );
}
