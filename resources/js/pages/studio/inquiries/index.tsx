import { Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Mail } from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { InquiryStateLabel } from '@/components/studio/inquiries/inquiry-state';
import { Button } from '@/components/ui/button';
import { friendlyDate } from '@/lib/friendly-date';
import { cn } from '@/lib/utils';
import { index, show as showInquiry } from '@/routes/studio/inquiries';
import type { InquiryRow } from '@/types';

type Props = {
    inquiries: InquiryRow[];
    paging: {
        from: number | null;
        to: number | null;
        total: number;
        page: number;
        lastPage: number;
        previousUrl: string | null;
        nextUrl: string | null;
    };
    /** Which messages are listed. */
    show: 'all' | 'waiting';
    /** How many messages wait for an answer, whatever is listed. */
    waiting: number;
    /** Whether any message has ever arrived. */
    hasAny: boolean;
};

function waitingWords(waiting: number): string {
    if (waiting === 0) {
        return 'No message is waiting for an answer.';
    }

    return waiting === 1
        ? '1 message is waiting for an answer.'
        : `${waiting} messages are waiting for an answer.`;
}

/**
 * Messages visitors sent through the Contact page, newest first. Each row
 * opens the message. What a visitor typed is shown as plain text.
 */
export default function InquiriesIndex({
    inquiries,
    paging,
    show,
    waiting,
    hasAny,
}: Props) {
    const choices = [
        { value: 'all', label: 'All messages', href: index().url },
        {
            value: 'waiting',
            label: 'Waiting for an answer',
            href: index({ query: { show: 'waiting' } }).url,
        },
    ] as const;

    return (
        <>
            <Head title="Messages" />

            <PageHeader
                title="Messages"
                description="What visitors have written to you through the Contact page of your site, newest first. Open a message to read it and to answer by email."
            />

            {!hasAny ? (
                <EmptyState
                    icon={Mail}
                    title="No messages yet"
                    description="When a visitor writes to you through the Contact page, the message will be listed here."
                />
            ) : (
                <>
                    <p
                        data-test="waiting-count"
                        className="mb-4 text-lg font-semibold"
                    >
                        {waitingWords(waiting)}
                    </p>

                    <nav aria-label="Which messages to show" className="mb-6">
                        <ul className="flex flex-wrap gap-3">
                            {choices.map((choice) => (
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
                                            href={choice.href}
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

                    {inquiries.length === 0 ? (
                        <EmptyState
                            icon={Mail}
                            title="Nothing is waiting"
                            description="Every message has been marked as answered."
                        />
                    ) : (
                        <>
                            <ItemList label="Messages">
                                {inquiries.map((inquiry) => (
                                    <ItemListRow
                                        key={inquiry.id}
                                        href={showInquiry.url(inquiry.id)}
                                        title={
                                            <span className="wrap-anywhere">
                                                {inquiry.name}
                                            </span>
                                        }
                                        aside={
                                            <InquiryStateLabel
                                                handled={inquiry.handled}
                                            />
                                        }
                                        meta={
                                            <>
                                                <span
                                                    className={cn(
                                                        'block wrap-anywhere',
                                                        !inquiry.handled &&
                                                            'text-foreground',
                                                    )}
                                                >
                                                    {inquiry.excerpt}
                                                </span>
                                                <span className="block">
                                                    {inquiry.piece && (
                                                        <>
                                                            About “
                                                            {inquiry.piece}”
                                                            {' · '}
                                                        </>
                                                    )}
                                                    <time dateTime={inquiry.at}>
                                                        {friendlyDate(
                                                            inquiry.at,
                                                        )}
                                                    </time>
                                                </span>
                                            </>
                                        }
                                    />
                                ))}
                            </ItemList>

                            {paging.lastPage > 1 && (
                                <nav
                                    aria-label="More messages"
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
                                                    Newer messages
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
                                                    Older messages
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
