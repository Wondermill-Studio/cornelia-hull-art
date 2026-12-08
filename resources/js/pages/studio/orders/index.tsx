import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Package, Search } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { OrderStatusLabel } from '@/components/studio/orders/order-status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { friendlyDate } from '@/lib/friendly-date';
import { index, show as showOrder } from '@/routes/studio/orders';
import type { OrderRow } from '@/types';

type Show = 'open' | 'to-do' | 'waiting' | 'sent' | 'refunded' | 'not-paid';

type Props = {
    orders: OrderRow[];
    paging: {
        from: number | null;
        to: number | null;
        total: number;
        page: number;
        lastPage: number;
        previousUrl: string | null;
        nextUrl: string | null;
    };
    filters: { show: Show; search: string };
    /** How many orders need something done, whatever is listed. */
    toDo: number;
    /** Whether any order has ever been made. */
    hasAny: boolean;
};

const CHOICES: { value: Show; label: string }[] = [
    { value: 'open', label: 'Orders' },
    { value: 'to-do', label: 'Needs doing' },
    { value: 'waiting', label: 'Waiting for payment' },
    { value: 'sent', label: 'Sent' },
    { value: 'refunded', label: 'Refunded' },
    { value: 'not-paid', label: 'Never paid' },
];

function toDoWords(toDo: number): string {
    if (toDo === 0) {
        return 'No order needs anything from you.';
    }

    return toDo === 1
        ? '1 order needs something from you.'
        : `${toDo} orders need something from you.`;
}

/**
 * Every order the shop has taken: those that need something done first
 * (the longest-waiting at the top), then those waiting to be paid, then
 * the rest, newest first. Each row says in one status where the order
 * stands, and in a sentence what to do next.
 */
export default function OrdersIndex({
    orders,
    paging,
    filters,
    toDo,
    hasAny,
}: Props) {
    const [search, setSearch] = useState(filters.search);

    const find = (event: FormEvent) => {
        event.preventDefault();
        router.get(
            index.url({
                query: search.trim() ? { search: search.trim() } : {},
            }),
            {},
            { preserveState: true },
        );
    };

    return (
        <>
            <Head title="Orders" />

            <PageHeader
                title="Orders"
                description="What has been ordered through the shop. Orders that need something from you come first. Open an order to see it in full and to mark it as sent."
            />

            {!hasAny ? (
                <EmptyState
                    icon={Package}
                    title="No orders yet"
                    description="When someone orders through the shop, the order will be listed here, and you will get an email once it is paid."
                />
            ) : (
                <>
                    <p
                        data-test="orders-to-do"
                        className="mb-4 text-lg font-semibold"
                    >
                        {toDoWords(toDo)}
                    </p>

                    <form
                        role="search"
                        onSubmit={find}
                        className="mb-6 flex max-w-2xl flex-wrap items-end gap-3"
                    >
                        <div className="grid min-w-0 flex-1 basis-64 gap-2">
                            <label
                                htmlFor="order-search"
                                className="text-base leading-snug font-semibold"
                            >
                                Find an order by its number, or by the buyer’s
                                name or email address
                            </label>
                            <Input
                                id="order-search"
                                type="search"
                                value={search}
                                autoComplete="off"
                                className="h-11 md:text-base"
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                            />
                        </div>
                        <Button
                            type="submit"
                            size="lg"
                            className="min-h-11 text-base"
                        >
                            <Search aria-hidden="true" />
                            Find
                        </Button>
                        {filters.search !== '' && (
                            <Button
                                asChild
                                variant="ghost"
                                size="lg"
                                className="min-h-11 text-base"
                            >
                                <Link href={index()}>Clear</Link>
                            </Button>
                        )}
                    </form>

                    {filters.search === '' ? (
                        <nav aria-label="Which orders to show" className="mb-6">
                            <ul className="flex flex-wrap gap-3">
                                {CHOICES.map((choice) => (
                                    <li key={choice.value}>
                                        <Button
                                            asChild
                                            size="lg"
                                            variant={
                                                filters.show === choice.value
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
                                                    filters.show ===
                                                    choice.value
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
                    ) : (
                        <p
                            data-test="orders-searched"
                            className="mb-6 text-base text-muted-foreground"
                        >
                            Looking through every order for “{filters.search}
                            ”.
                        </p>
                    )}

                    {orders.length === 0 ? (
                        <EmptyState
                            icon={filters.search ? Search : Package}
                            title={
                                filters.search
                                    ? 'Nothing matches'
                                    : 'No orders here'
                            }
                            description={
                                filters.search
                                    ? `No order has “${filters.search}” in its number, or in its buyer’s name or email address.`
                                    : filters.show === 'open'
                                      ? 'Orders that were never paid are under “Never paid”.'
                                      : 'No order is in this state at the moment.'
                            }
                        />
                    ) : (
                        <>
                            <ItemList label="Orders">
                                {orders.map((order) => (
                                    <ItemListRow
                                        key={order.id}
                                        href={showOrder.url(order.id)}
                                        title={
                                            <span className="wrap-anywhere">
                                                Order {order.number}
                                                {order.buyer && (
                                                    <>
                                                        {' · '}
                                                        {order.buyer}
                                                    </>
                                                )}
                                            </span>
                                        }
                                        aside={
                                            <OrderStatusLabel
                                                status={order.status}
                                            />
                                        }
                                        meta={
                                            <>
                                                <span className="block wrap-anywhere">
                                                    {order.what}
                                                    {' · '}
                                                    {order.total}
                                                    {' · '}
                                                    <time dateTime={order.at}>
                                                        {friendlyDate(order.at)}
                                                    </time>
                                                </span>
                                                <span
                                                    data-test="order-next"
                                                    className="block wrap-anywhere text-foreground"
                                                >
                                                    {order.status.next}
                                                </span>
                                            </>
                                        }
                                    />
                                ))}
                            </ItemList>

                            {paging.lastPage > 1 && (
                                <nav
                                    aria-label="More orders"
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
