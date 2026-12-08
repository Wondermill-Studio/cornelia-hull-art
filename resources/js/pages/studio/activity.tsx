import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, History } from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { friendlyDate } from '@/lib/friendly-date';
import { activity } from '@/routes/studio';
import type { ActivityRow } from '@/types';

type Props = {
    entries: ActivityRow[];
    paging: {
        from: number | null;
        to: number | null;
        total: number;
        page: number;
        lastPage: number;
        previousUrl: string | null;
        nextUrl: string | null;
    };
    /** What the list is narrowed to; empty means everything. */
    filters: { person: string; action: string };
    people: {
        people: { id: number; name: string }[];
        /** Whether anything in the log was done by no one (the system). */
        system: boolean;
    };
    actions: { value: string; label: string }[];
    /** Whether the log holds anything at all. */
    hasAny: boolean;
};

/** Stands for "no filter" in a menu, which cannot offer an empty value. */
const ALL = 'all';

/**
 * Who changed what, newest first. Read-only: there is nothing here to edit
 * or delete. It can be narrowed to one person and to one kind of change.
 */
export default function Activity({
    entries,
    paging,
    filters,
    people,
    actions,
    hasAny,
}: Props) {
    const narrowed = filters.person !== '' || filters.action !== '';

    const narrow = (next: Partial<Props['filters']>) => {
        const merged = { ...filters, ...next };

        router.get(
            activity.url(),
            {
                ...(merged.person ? { person: merged.person } : {}),
                ...(merged.action ? { action: merged.action } : {}),
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Activity" />

            <PageHeader
                title="Activity"
                description="Who changed what in the studio, newest first. This is a record to read. Nothing here can be changed."
            />

            {hasAny && (
                <div className="mb-6 grid gap-4 sm:grid-cols-2">
                    <div className="grid max-w-sm gap-2">
                        <Label
                            htmlFor="activity-person"
                            className="text-base leading-snug font-semibold"
                        >
                            Show changes by
                        </Label>
                        <Select
                            value={filters.person || ALL}
                            onValueChange={(value) =>
                                narrow({ person: value === ALL ? '' : value })
                            }
                        >
                            <SelectTrigger
                                id="activity-person"
                                className="h-11 w-full text-base"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL} className="text-base">
                                    Everyone
                                </SelectItem>
                                {people.people.map((person) => (
                                    <SelectItem
                                        key={person.id}
                                        value={String(person.id)}
                                        className="text-base"
                                    >
                                        {person.name}
                                    </SelectItem>
                                ))}
                                {people.system && (
                                    <SelectItem
                                        value="system"
                                        className="text-base"
                                    >
                                        The system
                                    </SelectItem>
                                )}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid max-w-sm gap-2">
                        <Label
                            htmlFor="activity-action"
                            className="text-base leading-snug font-semibold"
                        >
                            Show this kind of change
                        </Label>
                        <Select
                            value={filters.action || ALL}
                            onValueChange={(value) =>
                                narrow({ action: value === ALL ? '' : value })
                            }
                        >
                            <SelectTrigger
                                id="activity-action"
                                className="h-11 w-full text-base"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL} className="text-base">
                                    Every kind
                                </SelectItem>
                                {actions.map((action) => (
                                    <SelectItem
                                        key={action.value}
                                        value={action.value}
                                        className="text-base"
                                    >
                                        {action.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>
            )}

            {entries.length === 0 ? (
                hasAny && narrowed ? (
                    <EmptyState
                        icon={History}
                        title="Nothing matches"
                        description="No changes were found for that person and kind of change."
                        action={
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                className="text-base"
                                onClick={() =>
                                    narrow({ person: '', action: '' })
                                }
                            >
                                Show everything
                            </Button>
                        }
                    />
                ) : (
                    <EmptyState
                        icon={History}
                        title="Nothing has happened yet"
                        description="When anyone changes something in the studio, a line about it will appear here."
                    />
                )
            ) : (
                <>
                    <p className="mb-3 text-base text-muted-foreground">
                        {paging.total === 1
                            ? '1 change'
                            : `${paging.from} to ${paging.to} of ${paging.total} changes`}
                    </p>

                    <ItemList label="Changes">
                        {entries.map((entry) => (
                            <ItemListRow
                                key={entry.id}
                                title={entry.actionLabel}
                                href={entry.url ?? undefined}
                                meta={
                                    <>
                                        {entry.summary && (
                                            <span className="block text-foreground">
                                                {entry.summary}
                                            </span>
                                        )}
                                        <span className="block">
                                            {entry.who.name}
                                            {entry.who.note &&
                                                ` (${entry.who.note})`}
                                            {' · '}
                                            <time dateTime={entry.at}>
                                                {friendlyDate(entry.at)}
                                            </time>
                                        </span>
                                    </>
                                }
                            />
                        ))}
                    </ItemList>

                    {paging.lastPage > 1 && (
                        <nav
                            aria-label="More changes"
                            className="mt-6 flex flex-wrap items-center justify-between gap-4"
                        >
                            <p className="text-base text-muted-foreground">
                                Page {paging.page} of {paging.lastPage}
                            </p>
                            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                                {paging.previousUrl ? (
                                    <Button asChild variant="outline" size="lg">
                                        <Link href={paging.previousUrl}>
                                            <ChevronLeft aria-hidden="true" />
                                            Newer changes
                                        </Link>
                                    </Button>
                                ) : null}
                                {paging.nextUrl ? (
                                    <Button asChild variant="outline" size="lg">
                                        <Link href={paging.nextUrl}>
                                            Older changes
                                            <ChevronRight aria-hidden="true" />
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>
                        </nav>
                    )}
                </>
            )}
        </>
    );
}
