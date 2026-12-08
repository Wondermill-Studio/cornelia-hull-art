import { useForm } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { RichTextBlocks } from '@/components/rich-text/rich-text-blocks';
import { ArtworkImage } from '@/components/site/artwork-image';
import { Panel } from '@/components/site/panel';
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import type { PublicImage, PublicPageContent, PublicPageProps } from '@/types';

/** The piece a message is about ("Ask about this piece"). */
type AskedPiece = {
    slug: string;
    title: string;
    href: string;
    image: PublicImage;
};

type ContactProps = PublicPageProps & {
    page: PublicPageContent;
    form: {
        action: string;
        /** When this page's form was made, signed by the server. */
        started: string;
        /** A message was just sent from this page. */
        sent: boolean;
        limits: { name: number; email: number; message: number };
    };
    asking: AskedPiece | null;
    /** From a made-to-order series' page: the series, and words to begin with. */
    about?: { title: string; href: string; message: string } | null;
};

type Fields = {
    name: string;
    email: string;
    message: string;
    /** The field no person sees; left empty. */
    topic: string;
    started: string;
    piece: string;
};

/** Errors that belong to the form as a whole, not to one field. */
type FormErrors = Partial<Record<keyof Fields | 'form', string>>;

const fieldOrder = ['name', 'email', 'message'] as const;

/**
 * Contact: her page's words, then a form for a message
 * (App\Http\Controllers\Site\ContactController). The server checks
 * everything; this page keeps what was typed when a message is refused,
 * moves to the first field that needs attention, and says "thank you"
 * once the message is stored.
 */
export default function Contact({ page, form, asking, about }: ContactProps) {
    return (
        <article
            aria-labelledby="page-title"
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
        >
            <h1 id="page-title" className="text-h1 text-balance">
                {page.title}
            </h1>
            {page.intro && (
                <p className="text-lead whitespace-pre-line text-muted-foreground">
                    {page.intro}
                </p>
            )}
            {page.body && (
                <RichTextBlocks blocks={page.body} className="max-w-prose" />
            )}

            {form.sent ? (
                <Thanks asking={asking} />
            ) : (
                <MessageForm form={form} asking={asking} about={about} />
            )}
        </article>
    );
}

Contact.layout = publicPage();

function Thanks({ asking }: { asking: AskedPiece | null }) {
    const heading = useRef<HTMLHeadingElement>(null);

    // The page did not change, so say what happened where the form was.
    useEffect(() => {
        heading.current?.focus();
    }, []);

    return (
        <Panel asChild variant="solid" className="mt-4 p-6 sm:p-8 lg:p-10">
            <section
                aria-labelledby="contact-thanks"
                role="status"
                className="flex flex-col gap-4"
            >
                <h2
                    id="contact-thanks"
                    ref={heading}
                    tabIndex={-1}
                    className={cn('text-h3', focusRing)}
                >
                    Thank you. Your message has been sent.
                </h2>
                <p className="text-body text-muted-foreground">
                    It will be read and answered by email, at the address you
                    gave.
                </p>
                <div className="flex flex-wrap gap-x-7 gap-y-2">
                    {asking && (
                        <MoreLink href={asking.href}>
                            Back to {asking.title}
                        </MoreLink>
                    )}
                    <MoreLink href="/gallery">Go to the gallery</MoreLink>
                    <MoreLink href="/contact" plain>
                        Send another message
                    </MoreLink>
                </div>
            </section>
        </Panel>
    );
}

function MessageForm({
    form: { action, started, limits },
    asking,
    about,
}: Pick<ContactProps, 'form' | 'asking' | 'about'>) {
    const ids = useId();
    const id = (name: string) => `contact${ids}${name}`;
    const [piece, setPiece] = useState(asking);
    const [refusals, setRefusals] = useState(0);
    const alert = useRef<HTMLDivElement>(null);
    const { data, setData, post, processing, errors, transform } =
        useForm<Fields>({
            name: '',
            email: '',
            message: about?.message ?? '',
            topic: '',
            started,
            piece: asking?.slug ?? '',
        });
    const refused = errors as FormErrors;
    const general = refused.form ?? refused.started;

    // A form left open too long is given the page's newer stamp, so that
    // pressing Send again works.
    useEffect(() => {
        if (refused.started && data.started !== started) {
            setData('started', started);
        }
    }, [refused.started, data.started, started, setData]);

    // After a refusal: to the first field that needs attention, which
    // reads out its message; otherwise to the message about the form.
    useEffect(() => {
        if (refusals === 0) {
            return;
        }

        const first = fieldOrder.find((name) => refused[name]);
        const target = first
            ? document.getElementById(id(first))
            : alert.current;

        target?.focus();
        // Only when another refusal arrives, not on every keystroke.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [refusals]);

    transform((fields) => ({ ...fields, piece: piece?.slug ?? '' }));

    const send = (event: FormEvent) => {
        event.preventDefault();
        post(action, {
            preserveState: true,
            preserveScroll: true,
            onError: () => setRefusals((count) => count + 1),
        });
    };

    return (
        <section
            aria-labelledby="contact-form-title"
            className="mt-4 flex flex-col gap-6 border-t border-border pt-8"
        >
            <h2 id="contact-form-title" className="text-h3">
                {piece
                    ? 'Ask about this piece'
                    : about
                      ? 'Ask about a made-to-order piece'
                      : 'Send a message'}
            </h2>

            {about && !piece && (
                <p data-test="asked-series" className="text-body">
                    Your message is about{' '}
                    <SiteLink
                        href={about.href}
                        className={cn(
                            'font-semibold text-link underline underline-offset-4',
                            focusRing,
                        )}
                    >
                        {about.title}
                    </SiteLink>
                    , which Cornelia makes to order. Say which style you would
                    like and anything else she should know.
                </p>
            )}

            {piece && (
                <div
                    data-test="asked-piece"
                    className="flex items-center gap-4 rounded-tile border border-border bg-card p-3 text-card-foreground sm:gap-5 sm:p-4"
                >
                    <div className="flex size-20 shrink-0 items-center justify-center sm:size-24">
                        <ArtworkImage
                            image={{ ...piece.image, sizes: '96px' }}
                            fit="contain"
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <p className="text-small text-muted-foreground">
                            Your message is about
                        </p>
                        <p className="text-body font-semibold wrap-anywhere">
                            <SiteLink
                                href={piece.href}
                                className={cn(
                                    'underline-offset-4 hover:underline',
                                    focusRing,
                                )}
                            >
                                {piece.title}
                            </SiteLink>
                        </p>
                        <button
                            type="button"
                            onClick={() => setPiece(null)}
                            className={cn(
                                'w-fit cursor-pointer text-small text-link underline-offset-4 hover:underline',
                                focusRing,
                            )}
                        >
                            Not about this piece
                        </button>
                    </div>
                </div>
            )}

            <form
                noValidate
                onSubmit={send}
                aria-labelledby="contact-form-title"
                className="grid gap-6"
            >
                <div
                    ref={alert}
                    role="alert"
                    tabIndex={-1}
                    className={cn(
                        general &&
                            'rounded-tile border border-destructive p-4 text-body font-semibold text-destructive-foreground',
                        focusRing,
                    )}
                >
                    {general}
                </div>

                <FormField
                    id={id('name')}
                    label="Your name"
                    error={refused.name}
                >
                    {(described) => (
                        <Input
                            id={id('name')}
                            name="name"
                            autoComplete="name"
                            maxLength={limits.name}
                            value={data.name}
                            onChange={(event) =>
                                setData('name', event.target.value)
                            }
                            aria-required="true"
                            aria-invalid={refused.name ? true : undefined}
                            aria-describedby={described}
                            className="h-11 bg-background text-body md:text-body"
                        />
                    )}
                </FormField>

                <FormField
                    id={id('email')}
                    label="Your email address"
                    hint="So that you can be answered."
                    error={refused.email}
                >
                    {(described) => (
                        <Input
                            id={id('email')}
                            name="email"
                            type="email"
                            autoComplete="email"
                            maxLength={limits.email}
                            value={data.email}
                            onChange={(event) =>
                                setData('email', event.target.value)
                            }
                            aria-required="true"
                            aria-invalid={refused.email ? true : undefined}
                            aria-describedby={described}
                            className="h-11 bg-background text-body md:text-body"
                        />
                    )}
                </FormField>

                <FormField
                    id={id('message')}
                    label="Your message"
                    error={refused.message}
                >
                    {(described) => (
                        <Textarea
                            id={id('message')}
                            name="message"
                            rows={7}
                            maxLength={limits.message}
                            value={data.message}
                            onChange={(event) =>
                                setData('message', event.target.value)
                            }
                            aria-required="true"
                            aria-invalid={refused.message ? true : undefined}
                            aria-describedby={described}
                            className="min-h-40 bg-background text-body md:text-body"
                        />
                    )}
                </FormField>

                {/* Not for people: hidden from sight, the keyboard and
                    assistive technology. Only a program fills it in. */}
                <div aria-hidden="true" className="sr-only">
                    <label htmlFor={id('topic')}>Leave this field empty</label>
                    <input
                        id={id('topic')}
                        name="topic"
                        type="text"
                        tabIndex={-1}
                        autoComplete="off"
                        value={data.topic}
                        onChange={(event) =>
                            setData('topic', event.target.value)
                        }
                    />
                </div>

                <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <Button
                        type="submit"
                        size="lg"
                        disabled={processing}
                        className="text-small tracking-caps uppercase"
                    >
                        {processing ? 'Sending…' : 'Send message'}
                    </Button>
                    <p className="text-small text-muted-foreground">
                        Your name and email address are used only to answer you.
                    </p>
                </div>
            </form>
        </section>
    );
}

function FormField({
    id,
    label,
    hint,
    error,
    children,
}: {
    id: string;
    label: string;
    hint?: string;
    error?: string;
    /** The control, given the ids of the words that describe it. */
    children: (describedBy: string | undefined) => ReactNode;
}) {
    const hintId = hint ? `${id}-hint` : undefined;
    const errorId = error ? `${id}-error` : undefined;

    return (
        <div className="grid gap-2">
            <Label
                htmlFor={id}
                className="text-body leading-snug font-semibold"
            >
                {label}
            </Label>
            {hint && (
                <p id={hintId} className="text-small text-muted-foreground">
                    {hint}
                </p>
            )}
            {error && (
                <p
                    id={errorId}
                    className="text-body font-semibold text-destructive-foreground"
                >
                    {error}
                </p>
            )}
            {children([errorId, hintId].filter(Boolean).join(' ') || undefined)}
        </div>
    );
}
