import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    Hammer,
    ImageIcon,
    Plus,
    RotateCcw,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { EmptyState, PageHeader, StatusLabel } from '@/components/studio';
import type { StudioStatus } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import { cn } from '@/lib/utils';
import { edit, index, move, restore, store } from '@/routes/studio/series';

type Row = {
    id: number;
    title: string;
    hasTitle: boolean;
    status: StudioStatus;
    statusLabel: string;
    onSite: boolean;
    /** "Bought directly" or "Approved by you first". */
    orderMode: string;
    price: string | null;
    styles: number;
    cover: { url: string; width: number; height: number } | null;
    changedAgo: string | null;
    changedAt: string | null;
    canMoveUp: boolean;
    canMoveDown: boolean;
    trashed: boolean;
    trashedAgo: string | null;
    trashedAt: string | null;
};

type Props = {
    series: Row[];
    filters: { state: 'all' | 'trash' };
    counts: { all: number; trash: number };
    /** Whether visitors are offered made to order at all (Site settings). */
    offered: boolean;
};

const TOUCH = 'min-h-11 text-base';

/**
 * What Cornelia makes to order: her series, in the order the site's "Made
 * to order" page shows them, which Move up and Move down change. "Add a
 * series" makes an untitled draft and opens it; series moved to the trash
 * are in the Trash, where each can be restored. While made to order is off
 * in Site settings the list says so first: none of it is on the site.
 */
export default function SeriesIndex({
    series,
    filters,
    counts,
    offered,
}: Props) {
    const inTrash = filters.state === 'trash';
    const [busy, setBusy] = useState(false);
    // Names the draft this press means to make, so a second press, or an
    // answer that was lost, opens the same one.
    const [startId] = useState(() => crypto.randomUUID());

    const add = () =>
        router.post(
            store.url(),
            { start_id: startId },
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );

    const moveRow = (row: Row, direction: 'up' | 'down') =>
        router.post(
            move.url(row.id),
            { direction },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );

    const restoreRow = (row: Row) => {
        const sent = submission();

        router.post(
            restore.url(row.id),
            {},
            {
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    if (sent.confirmed()) {
                        toast.success(
                            row.onSite
                                ? `“${row.title}” is back, and on the site again.`
                                : `“${row.title}” is back with your series.`,
                        );
                    } else {
                        toast.error(ACTION_NOT_CONFIRMED);
                    }
                },
            },
        );
    };

    const addButton = (
        <Button
            type="button"
            size="lg"
            className="text-base"
            disabled={busy}
            onClick={add}
        >
            <Plus aria-hidden="true" />
            Add a series
        </Button>
    );

    return (
        <>
            <Head title={inTrash ? 'Trash: made to order' : 'Made to order'} />

            <PageHeader
                title={inTrash ? 'Trash: made to order' : 'Made to order'}
                description={
                    inTrash
                        ? 'Series you moved to the trash. Nothing here is deleted.'
                        : 'The series you make to order, such as felted animals: each with its styles, its photos and how a piece from it is bought. They are listed here in the order your site shows them.'
                }
                action={inTrash ? undefined : addButton}
            />

            {!offered && (
                <p
                    data-test="made-to-order-off"
                    className="mb-6 max-w-3xl rounded-xl border-2 border-foreground bg-card p-4 text-base font-semibold text-card-foreground"
                >
                    Made to order is off, so visitors see none of this: your
                    site has no Made to order page and no series can be ordered.
                    You can still work on your series here. Turn it back on in
                    Site settings, and every series that is on the site is shown
                    again.
                </p>
            )}

            {series.length === 0 ? (
                inTrash ? (
                    <EmptyState
                        icon={Trash2}
                        title="The trash is empty"
                        description="Series you move to the trash wait here until you want them back."
                    />
                ) : (
                    <EmptyState
                        icon={Hammer}
                        title="No series yet"
                        description="Add a series to offer pieces you make to order. Nothing is on the site until you put it there."
                        action={addButton}
                    />
                )
            ) : (
                <ul
                    aria-label={
                        inTrash ? 'Series in the trash' : 'Made-to-order series'
                    }
                    data-slot="item-list"
                    className="divide-y divide-border overflow-hidden rounded-xl border border-border bg-card text-card-foreground"
                >
                    {series.map((row) => {
                        const details = [
                            row.orderMode,
                            row.price,
                            row.styles === 0
                                ? null
                                : row.styles === 1
                                  ? '1 style'
                                  : `${row.styles} styles`,
                        ].filter((detail): detail is string => Boolean(detail));
                        const titleClass = cn(
                            'text-lg font-semibold break-words',
                            !row.hasTitle &&
                                'font-medium text-muted-foreground italic',
                        );

                        return (
                            <li
                                key={row.id}
                                data-slot="item-list-row"
                                data-series-id={row.id}
                                className="flex min-h-24 flex-wrap items-center gap-x-5 gap-y-3 px-5 py-4"
                            >
                                <div className="flex h-16 w-20 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted">
                                    {row.cover ? (
                                        <img
                                            src={row.cover.url}
                                            alt=""
                                            width={row.cover.width}
                                            height={row.cover.height}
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
                                    {row.trashed ? (
                                        <p className={titleClass}>
                                            {row.title}
                                        </p>
                                    ) : (
                                        <Link
                                            href={edit.url(row.id)}
                                            className={cn(
                                                titleClass,
                                                'rounded-sm text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
                                            )}
                                        >
                                            {row.title}
                                        </Link>
                                    )}
                                    {details.length > 0 && (
                                        <p className="text-base">
                                            {details.join(' · ')}
                                        </p>
                                    )}
                                    <p className="text-base text-muted-foreground">
                                        {row.trashed
                                            ? row.trashedAgo && (
                                                  <>
                                                      Moved to the trash{' '}
                                                      <time
                                                          dateTime={
                                                              row.trashedAt ??
                                                              undefined
                                                          }
                                                      >
                                                          {row.trashedAgo}
                                                      </time>
                                                      {row.onSite &&
                                                          '. Restoring it puts it back on the site.'}
                                                  </>
                                              )
                                            : row.changedAgo && (
                                                  <>
                                                      Changed{' '}
                                                      <time
                                                          dateTime={
                                                              row.changedAt ??
                                                              undefined
                                                          }
                                                      >
                                                          {row.changedAgo}
                                                      </time>
                                                  </>
                                              )}
                                    </p>
                                </div>

                                <div className="flex shrink-0 flex-wrap items-center gap-2">
                                    {row.trashed ? (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className={TOUCH}
                                            disabled={busy}
                                            aria-label={`Restore ${row.title}`}
                                            onClick={() => restoreRow(row)}
                                        >
                                            <RotateCcw aria-hidden="true" />
                                            Restore
                                        </Button>
                                    ) : (
                                        <>
                                            <StatusLabel
                                                status={row.status}
                                                label={row.statusLabel}
                                            />
                                            <Button
                                                type="button"
                                                variant="outline"
                                                className={TOUCH}
                                                disabled={
                                                    busy || !row.canMoveUp
                                                }
                                                aria-label={`Move up: ${row.title}`}
                                                onClick={() =>
                                                    moveRow(row, 'up')
                                                }
                                            >
                                                <ArrowUp aria-hidden="true" />
                                                Move up
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                className={TOUCH}
                                                disabled={
                                                    busy || !row.canMoveDown
                                                }
                                                aria-label={`Move down: ${row.title}`}
                                                onClick={() =>
                                                    moveRow(row, 'down')
                                                }
                                            >
                                                <ArrowDown aria-hidden="true" />
                                                Move down
                                            </Button>
                                        </>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}

            <p className="mt-6">
                {inTrash ? (
                    <Link
                        href={index()}
                        className="inline-flex min-h-11 items-center gap-2 rounded-sm text-base font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        All series
                    </Link>
                ) : (
                    <Link
                        href={index({ query: { state: 'trash' } })}
                        className="inline-flex min-h-11 items-center gap-2 rounded-sm text-base font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <Trash2 aria-hidden="true" className="size-5" />
                        {counts.trash === 0
                            ? 'Trash (empty)'
                            : counts.trash === 1
                              ? 'Trash (1 series)'
                              : `Trash (${counts.trash} series)`}
                    </Link>
                )}
            </p>
        </>
    );
}
