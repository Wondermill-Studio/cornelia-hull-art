import { Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, MessageSquareQuote } from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { RequestStatusLabel } from '@/components/studio/requests/request-status';
import { Button } from '@/components/ui/button';
import { friendlyDate } from '@/lib/friendly-date';
import { index, show as showRequest } from '@/routes/studio/requests';
import type { RequestRow } from '@/types';

type Show = 'open' | 'done' | 'all';

type Props = {
    requests: RequestRow[];
    paging: {
        from: number | null;
        to: number | null;
        total: number;
        page: number;
        lastPage: number;
        previousUrl: string | null;
        nextUrl: string | null;
    };
    show: Show;
    /** How many requests wait for her, whatever is listed. */
    toDo: number;
    /** Whether any request has ever arrived. */
    hasAny: boolean;
};

const CHOICES: { value: Show; label: string }[] = [
    { value: 'open', label: 'Open' },
    { value: 'done', label: 'Finished' },
    { value: 'all', label: 'All' },
];

function toDoWords(toDo: number): string {
    if (toDo === 0) {
        return 'No request is waiting for you.';
    }

    return toDo === 1
        ? '1 request is waiting for you.'
        : `${toDo} requests are waiting for you.`;
}

/**
 * What visitors have asked Cornelia to make: a piece from a series she
 * agrees first, or a commission. Those that wait for her come first, the
 * longest-waiting at the top. Each row says in one status where the
 * request stands, and in a sentence what to do next.
 */
export default function RequestsIndex({
    requests,
    paging,
    show,
    toDo,
    hasAny,
}: Props) {
    return (
        <>
            <Head title="Requests" />

            <PageHeader
                title="Requests"
                description="What people have asked you to make: a piece from a made-to-order series, or a commission. Nothing is paid until you send a quote and the person who asked accepts it. Open a request to read it, write a quote, or decline."
            />

            {!hasAny ? (
                <EmptyState
                    icon={MessageSquareQuote}
                    title="No requests yet"
                    description="When someone asks for a piece through the website, the request will be listed here, and you will get an email."
                />
            ) : (
                <>
                    <p
                        data-test="requests-to-do"
                        className="mb-4 text-lg font-semibold"
                    >
                        {toDoWords(toDo)}
                    </p>

                    <nav aria-label="Which requests to show" className="mb-6">
                        <ul className="flex flex-wrap gap-3">
                            {CHOICES.map((choice) => (
                                <li key={choice.value}>
                                    <Button
                                        asChild
                                        size="lg"
                                        variant={
                                            show === choice.value
                                                ? 'default'
                                                : 'outline'
                                        }
                                        className="text-base"
                                    >
                                        <Link
                                            href={index.url({
                                                query:
                                                    choice.value === 'open'
                                                        ? {}
                                                        : {
                                                              show: choice.value,
                                                          },
                                            })}
                                            aria-current={
                                                show === choice.value
                                                    ? 'page'
                                                    : undefined
                                            }
                                        >
                                            {choice.label}
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </nav>

                    {requests.length === 0 ? (
                        <EmptyState
                            icon={MessageSquareQuote}
                            title="No requests here"
                            description={
                                show === 'open'
                                    ? 'Every request is paid, declined or closed. They are under “Finished”.'
                                    : 'No request is finished yet.'
                            }
                        />
                    ) : (
                        <>
                            <ItemList label="Requests">
                                {requests.map((request) => (
                                    <ItemListRow
                                        key={request.id}
                                        href={showRequest.url(request.id)}
                                        title={
                                            <span className="wrap-anywhere">
                                                {request.name}
                                                {' · '}
                                                {request.kindLabel}
                                            </span>
                                        }
                                        aside={
                                            <RequestStatusLabel
                                                status={request.status}
                                            />
                                        }
                                        meta={
                                            <>
                                                <span className="block wrap-anywhere">
                                                    {request.what}
                                                    {' · '}
                                                    <time dateTime={request.at}>
                                                        {friendlyDate(
                                                            request.at,
                                                        )}
                                                    </time>
                                                </span>
                                                {request.excerpt && (
                                                    <span className="block wrap-anywhere">
                                                        “{request.excerpt}”
                                                    </span>
                                                )}
                                                <span
                                                    data-test="request-next"
                                                    className="block wrap-anywhere text-foreground"
                                                >
                                                    {request.status.next}
                                                </span>
                                            </>
                                        }
                                    />
                                ))}
                            </ItemList>

                            {paging.lastPage > 1 && (
                                <nav
                                    aria-label="More requests"
                                    className="mt-6 flex flex-wrap items-center justify-between gap-4"
                                >
                                    <p className="text-base text-muted-foreground">
                                        Page {paging.page} of {paging.lastPage}
                                    </p>
                                    <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                                        {paging.previousUrl ? (
                                            <Button
                                                asChild
                                                variant="outline"
                                                size="lg"
                                            >
                                                <Link href={paging.previousUrl}>
                                                    <ChevronLeft aria-hidden="true" />
                                                    Previous page
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {paging.nextUrl ? (
                                            <Button
                                                asChild
                                                variant="outline"
                                                size="lg"
                                            >
                                                <Link href={paging.nextUrl}>
                                                    Next page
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
            )}
        </>
    );
}
