import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Check, Copy, Mail, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { PageHeader } from '@/components/studio';
import { InquiryStateLabel } from '@/components/studio/inquiries/inquiry-state';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';
import { friendlyDateInSentence } from '@/lib/friendly-date';
import { ACTION_NOT_CONFIRMED, submission } from '@/lib/submission';
import { handled, index, waiting } from '@/routes/studio/inquiries';
import type { InquiryDetail } from '@/types';

type Props = { inquiry: InquiryDetail };

const linkClass =
    'rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring';

/**
 * One visitor's message, in full, with who sent it and which piece it is
 * about. She answers from her own email ("Answer by email" opens it with
 * the address filled in), then marks the message as answered here; that
 * can be taken back. Everything the visitor typed is shown as plain text.
 */
export default function InquiryShow({ inquiry }: Props) {
    const [copied, copy] = useClipboard();
    const [busy, setBusy] = useState(false);
    const [refusal, setRefusal] = useState<string | null>(null);

    const mark = (url: string, done: string) => {
        const sent = submission();

        router.post(
            url,
            {},
            {
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => {
                    setBusy(true);
                    setRefusal(null);
                },
                onFinish: () => setBusy(false),
                onError: () =>
                    setRefusal('That could not be done. Please try again.'),
                onSuccess: () =>
                    sent.confirmed()
                        ? toast.success(done)
                        : setRefusal(ACTION_NOT_CONFIRMED),
            },
        );
    };

    const subject = inquiry.piece
        ? `Your message about “${inquiry.piece.title}”`
        : 'Your message';
    const mailto = `mailto:${encodeURIComponent(inquiry.email)}?subject=${encodeURIComponent(subject)}`;

    return (
        <>
            <Head title={`Message from ${inquiry.name}`} />

            <p className="mb-4">
                <Link href={index()} className={linkClass}>
                    <ArrowLeft
                        aria-hidden="true"
                        className="mr-1 inline size-4 align-[-0.125em]"
                    />
                    All messages
                </Link>
            </p>

            <PageHeader
                title={`Message from ${inquiry.name}`}
                description={
                    <>
                        Sent through the Contact page of your site,{' '}
                        <time dateTime={inquiry.at}>
                            {friendlyDateInSentence(inquiry.at)}
                        </time>
                        .
                    </>
                }
                action={<InquiryStateLabel handled={inquiry.handled} />}
            />

            <div className="grid max-w-3xl gap-8">
                <dl className="grid gap-x-6 gap-y-3 text-lg sm:grid-cols-[auto_1fr]">
                    <dt className="font-semibold">From</dt>
                    <dd className="wrap-anywhere">{inquiry.name}</dd>
                    <dt className="font-semibold">Email address</dt>
                    <dd className="wrap-anywhere">{inquiry.email}</dd>
                    {inquiry.piece && (
                        <>
                            <dt className="font-semibold">About the piece</dt>
                            <dd className="wrap-anywhere">
                                {inquiry.piece.url ? (
                                    <Link
                                        href={inquiry.piece.url}
                                        className={linkClass}
                                    >
                                        {inquiry.piece.title}
                                    </Link>
                                ) : (
                                    inquiry.piece.title
                                )}
                                {inquiry.piece.trashed && (
                                    <span className="text-muted-foreground">
                                        {' '}
                                        (now in the trash)
                                    </span>
                                )}
                            </dd>
                        </>
                    )}
                </dl>

                <section aria-labelledby="inquiry-message">
                    <h2
                        id="inquiry-message"
                        className="mb-3 text-2xl font-semibold"
                    >
                        The message
                    </h2>
                    <p
                        data-test="inquiry-message"
                        className="rounded-xl border border-border bg-card p-5 text-lg wrap-anywhere whitespace-pre-line text-card-foreground"
                    >
                        {inquiry.message}
                    </p>
                    <p className="mt-3 text-base text-muted-foreground">
                        This was written by a visitor. Take the usual care with
                        any web address in it, as you would with an email from
                        someone you do not know.
                    </p>
                </section>

                {refusal && (
                    <p
                        role="alert"
                        className="text-base font-medium text-destructive-foreground"
                    >
                        {refusal}
                    </p>
                )}

                <div className="flex flex-wrap items-center gap-3 [&_[data-slot=button]]:text-base">
                    <Button asChild size="lg" variant="outline">
                        <a href={mailto}>
                            <Mail aria-hidden="true" />
                            Answer by email
                        </a>
                    </Button>
                    {/* For when her email is a web page, or the link
                        above opens nothing: as on orders and requests. */}
                    <Button
                        type="button"
                        size="lg"
                        variant="outline"
                        onClick={() => copy(inquiry.email)}
                    >
                        <Copy aria-hidden="true" />
                        Copy the email address
                    </Button>

                    {inquiry.handled ? (
                        <Button
                            type="button"
                            size="lg"
                            variant="outline"
                            disabled={busy}
                            onClick={() =>
                                mark(
                                    waiting.url(inquiry.id),
                                    'The message is waiting for an answer again.',
                                )
                            }
                        >
                            <Undo2 aria-hidden="true" />
                            Mark as not answered
                        </Button>
                    ) : (
                        <Button
                            type="button"
                            size="lg"
                            disabled={busy}
                            onClick={() =>
                                mark(
                                    handled.url(inquiry.id),
                                    'The message is marked as answered.',
                                )
                            }
                        >
                            <Check aria-hidden="true" />
                            Mark as answered
                        </Button>
                    )}
                </div>

                <p role="status" className="text-base text-muted-foreground">
                    {copied !== null && 'The email address is copied.'}
                </p>

                {inquiry.handled && inquiry.handledAt && (
                    <p className="text-base text-muted-foreground">
                        Marked as answered{' '}
                        <time dateTime={inquiry.handledAt}>
                            {friendlyDateInSentence(inquiry.handledAt)}
                        </time>
                        .
                    </p>
                )}
            </div>
        </>
    );
}
