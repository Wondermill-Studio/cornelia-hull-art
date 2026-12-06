import { Head, Link, router } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    ImageIcon,
    Palette,
    Plus,
    RotateCcw,
    Search,
    Trash2,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { toast } from 'sonner';
import { EmptyState, PageHeader, StatusLabel } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import { cn } from '@/lib/utils';
import { create, edit, index, restore } from '@/routes/studio/artwork';
import type { ArtworkListRow } from '@/types';

type State = 'all' | 'draft' | 'published' | 'archived' | 'trash';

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
    filters: { state: State; search: string };
    counts: Record<State, number>;
};

const FILTERS: { state: State; label: string }[] = [
    { state: 'all', label: 'All' },
    { state: 'draft', label: 'Drafts' },
    { state: 'published', label: 'On the site' },
    { state: 'archived', label: 'Hidden' },
    { state: 'trash', label: 'Trash' },
];

const TOUCH = 'min-h-11 text-base';

/**
 * Every piece, in the site's order, with its cover, collection and whether
 * it is for sale. Find one by its title, or show only drafts, those on the
 * site, hidden ones or the Trash, where each can be restored. "Add a piece"
 * opens the wizard.
 */
export default function ArtworkIndex({
    pieces,
    paging,
    filters,
    counts,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [restoring, setRestoring] = useState<number | null>(null);
    const inTrash = filters.state === 'trash';

    const visit = (next: Partial<Props['filters']>) => {
        const merged = { ...filters, ...next };

        router.get(
            index.url(),
            {
                ...(merged.state !== 'all' ? { state: merged.state } : {}),
                ...(merged.search.trim()
                    ? { search: merged.search.trim() }
                    : {}),
            },
            { preserveState: true, replace: true },
        );
    };

    const find = (event: FormEvent) => {
        event.preventDefault();
        visit({ search });
    };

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

            <nav aria-label="Show" className="mb-6">
                <ul className="flex flex-wrap gap-2">
                    {FILTERS.map((filter) => (
                        <li key={filter.state}>
                            <Link
                                href={index.url({
                                    query: {
                                        ...(filter.state !== 'all'
                                            ? { state: filter.state }
                                            : {}),
                                        ...(filters.search
                                            ? { search: filters.search }
                                            : {}),
                                    },
                                })}
                                preserveState
                                aria-current={
                                    filters.state === filter.state
                                        ? 'page'
                                        : undefined
                                }
                                className={cn(
                                    'inline-flex min-h-11 items-center gap-2 rounded-full border border-border px-4 text-base outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
                                    filters.state === filter.state
                                        ? 'border-primary bg-primary font-semibold text-primary-foreground'
                                        : 'bg-background hover:bg-accent',
                                )}
                            >
                                {filter.state === 'trash' && (
                                    <Trash2
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                )}
                                {filter.label}
                                <span className="tabular-nums">
                                    ({counts[filter.state]})
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            </nav>

            {pieces.length === 0 ? (
                counts.all === 0 && counts.trash === 0 ? (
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
                ) : inTrash && filters.search === '' ? (
                    <EmptyState
                        icon={Trash2}
                        title="The trash is empty"
                        description="Pieces you move to the trash wait here until you want them back."
                    />
                ) : (
                    <EmptyState
                        icon={Search}
                        title="Nothing matches"
                        description={
                            filters.search
                                ? `No piece here has “${filters.search}” in its title.`
                                : 'There are no pieces here.'
                        }
                        action={
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className={TOUCH}
                                onClick={() => {
                                    setSearch('');
                                    visit({ search: '', state: 'all' });
                                }}
                            >
                                Show all pieces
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
                        {inTrash &&
                            '. Restore puts a piece back just as it was.'}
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
        </>
    );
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

    return (
        <li
            data-slot="item-list-row"
            data-piece-id={piece.id}
            className={cn(
                'relative flex min-h-24 flex-wrap items-center gap-x-5 gap-y-3 px-5 py-4',
                !piece.trashed && 'focus-within:bg-accent hover:bg-accent',
            )}
        >
            <div className="flex h-16 w-20 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted">
                {piece.cover ? (
                    <img
                        src={piece.cover.url}
                        alt=""
                        width={piece.cover.width}
                        height={piece.cover.height}
                        decoding="async"
                        className="block h-auto max-h-full w-auto max-w-full object-contain"
                    />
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

            <div className="relative shrink-0">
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
