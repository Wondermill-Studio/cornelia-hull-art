import { Panel } from '@/components/site/panel';
import { MoreLink } from '@/components/site/site-link';
import { publicPage } from '@/layouts/public-layout';
import type { PublicPageProps } from '@/types';

type RequestState =
    | 'received'
    | 'quoted'
    | 'ran-out'
    | 'reviewing'
    | 'paid'
    | 'declined'
    | 'closed';

type RequestProps = PublicPageProps & {
    request: {
        state: RequestState;
        /** An individual commission, as against a piece from a series. */
        commission: boolean;
        sent?: string;
        /** What she chose or answered, in the words she was shown. */
        asked: { label: string; value: string }[];
        /** What she wrote, as she wrote it. */
        message?: string;
        /** What Cornelia wrote to her when declining. */
        declineNote?: string;
        /** The last day an open quote can be paid. */
        payUntil?: string;
    };
    /** The order that paid for it. */
    orderHref: string | null;
    contactHref: string | null;
    galleryHref: string;
};

const words: Record<RequestState, { title: string; text: string }> = {
    received: {
        title: 'Cornelia has your request',
        text: 'She will read it and write back to you by email, at the address you gave. Nothing is paid, and nothing is owed, unless you later accept a quote from her.',
    },
    quoted: {
        title: 'Cornelia has sent you a quote',
        text: 'The quote is in an email she sent you, with a link to see it and to pay. If you cannot find the email, look in your spam folder, or reply to an earlier email from her.',
    },
    'ran-out': {
        title: 'The quote Cornelia sent has run out',
        text: 'It was not paid by its last day, so it can no longer be paid. If you would still like the piece, reply to her email and ask for a new quote.',
    },
    reviewing: {
        title: 'Cornelia is looking at your request again',
        text: 'The quote she sent is no longer open. She will write to you by email.',
    },
    paid: {
        title: 'Agreed and paid',
        text: 'Thank you. Your piece will be made for you, then sent. Your order’s own page shows how it is getting on.',
    },
    declined: {
        title: 'Cornelia could not take this request',
        text: 'She has read it, and she is sorry that she cannot take it on. Nothing was charged.',
    },
    closed: {
        title: 'This request is closed',
        text: 'Nothing more will happen with it, and nothing was charged. If you would still like a piece, you are welcome to write to Cornelia.',
    },
};

/**
 * The requester's own page for her request
 * (App\Http\Controllers\Shop\RequestPageController): where it stands, in
 * plain words, and what she asked for. It shows no price and no quote: a
 * quote has its own page, reached by the link in its own email.
 */
export default function Request({
    request,
    orderHref,
    contactHref,
    galleryHref,
}: RequestProps) {
    const state = words[request.state];

    return (
        <article
            aria-labelledby="page-title"
            data-state={request.state}
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
        >
            <div className="flex flex-col gap-3">
                <p className="text-small text-muted-foreground">
                    {request.commission
                        ? 'Your commission request'
                        : 'Your made-to-order request'}
                    {request.sent ? ` · sent ${request.sent}` : ''}
                </p>
                <h1 id="page-title" className="text-h1 text-balance">
                    {state.title}
                </h1>
                <p role="status" className="text-lead text-muted-foreground">
                    {state.text}
                    {request.state === 'quoted' && request.payUntil
                        ? ` It can be paid until ${request.payUntil}.`
                        : ''}
                </p>
            </div>

            {request.declineNote && (
                <section
                    aria-labelledby="request-decline-note"
                    className="flex flex-col gap-2"
                >
                    <h2 id="request-decline-note" className="text-h4">
                        What Cornelia wrote
                    </h2>
                    <p
                        data-test="request-decline-note"
                        className="text-body wrap-anywhere whitespace-pre-line"
                    >
                        {request.declineNote}
                    </p>
                </section>
            )}

            {orderHref && <MoreLink href={orderHref}>See your order</MoreLink>}

            <Panel asChild variant="solid" className="p-6 sm:p-8 lg:p-8">
                <section
                    aria-labelledby="request-asked"
                    className="flex flex-col gap-4 text-body"
                >
                    <h2 id="request-asked" className="text-h4">
                        What you asked for
                    </h2>
                    <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-[auto_1fr]">
                        {request.asked.map((row) => (
                            <div key={row.label} className="contents">
                                <dt className="text-muted-foreground">
                                    {row.label}
                                </dt>
                                <dd className="wrap-anywhere">{row.value}</dd>
                            </div>
                        ))}
                    </dl>
                    {request.message && (
                        <p
                            data-test="request-message"
                            className="wrap-anywhere whitespace-pre-line"
                        >
                            {request.message}
                        </p>
                    )}
                    <p className="text-small text-muted-foreground">
                        Anyone who has the address of this page can see it. Keep
                        it to come back to your request.
                    </p>
                </section>
            </Panel>

            <div className="flex flex-wrap gap-x-7 gap-y-2">
                {contactHref &&
                    request.state !== 'paid' &&
                    request.state !== 'quoted' && (
                        <MoreLink href={contactHref}>
                            Write to Cornelia
                        </MoreLink>
                    )}
                <MoreLink href={galleryHref} plain>
                    Go to the gallery
                </MoreLink>
            </div>
        </article>
    );
}

Request.layout = publicPage();
