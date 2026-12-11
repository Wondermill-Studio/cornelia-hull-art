import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { RichTextBlocks } from '@/components/rich-text/rich-text-blocks';
import { FormField } from '@/components/site/form-field';
import {
    controlClass,
    FormAlert,
    PhotosByEmail,
    RequestThanks,
    selectClass,
    Trap,
    WhoFields,
    WithinUs,
} from '@/components/site/request-form';
import type { RequestFields } from '@/components/site/request-form';
import { focusRing, MoreLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import type { PublicPageContent, PublicPageProps } from '@/types';

type Choice = { value: string; label: string };

type CommissionsProps = PublicPageProps & {
    /** Her own words about commissions, once she has put them on the site. */
    page: PublicPageContent | null;
    title: string;
    form: {
        action: string;
        /** When this page's form was made, signed by the server. */
        started: string;
        pieces: Choice[];
        sizes: Choice[];
        budgets: Choice[];
        /** The earliest day "needed by" can name. */
        today: string;
        limits: { name: number; email: number; message: number; short: number };
        /** A request was just sent from this page. */
        sent: boolean;
        requestHref: string | null;
    };
};

type Fields = RequestFields & {
    piece: string;
    subject: string;
    size: string;
    occasion: string;
    needed_by: string;
    budget: string;
};

type FormErrors = Partial<Record<keyof Fields | 'form', string>>;

const fieldOrder = [
    'piece',
    'subject',
    'size',
    'occasion',
    'needed_by',
    'budget',
    'message',
    'name',
    'email',
    'within_us',
] as const;

/**
 * Commissions: her words, then the guided form for asking for an
 * individual piece (App\Http\Controllers\Site\CommissionController). A
 * few fixed questions and a description; nothing is priced or paid here.
 * The server checks everything; this page keeps what was typed when a
 * request is refused and moves to the first field that needs attention.
 */
export default function Commissions({ page, title, form }: CommissionsProps) {
    return (
        <article
            aria-labelledby="page-title"
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
        >
            <h1 id="page-title" className="text-h1 text-balance">
                {title}
            </h1>
            {page?.intro && (
                <p className="text-lead whitespace-pre-line text-muted-foreground">
                    {page.intro}
                </p>
            )}
            {page?.body && (
                <RichTextBlocks blocks={page.body} className="max-w-prose" />
            )}

            {form.sent ? (
                <RequestThanks requestHref={form.requestHref}>
                    <MoreLink href="/gallery">Go to the gallery</MoreLink>
                </RequestThanks>
            ) : (
                <CommissionForm form={form} />
            )}
        </article>
    );
}

Commissions.layout = publicPage({ transition: { preset: 'turn-right' } });

function CommissionForm({
    form: { action, started, pieces, sizes, budgets, today, limits },
}: Pick<CommissionsProps, 'form'>) {
    const ids = useId();
    const id = (name: string) => `commission${ids}${name}`;
    const [refusals, setRefusals] = useState(0);
    const alert = useRef<HTMLDivElement>(null);
    const { data, setData, post, processing, errors } = useForm<Fields>({
        piece: '',
        subject: '',
        size: '',
        occasion: '',
        needed_by: '',
        budget: '',
        message: '',
        name: '',
        email: '',
        within_us: false,
        topic: '',
        started,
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

    const send = (event: FormEvent) => {
        event.preventDefault();
        post(action, {
            preserveState: true,
            preserveScroll: true,
            onError: () => setRefusals((count) => count + 1),
        });
    };

    const choice = (
        name: 'size' | 'budget',
        label: string,
        hint: string,
        options: Choice[],
    ) => (
        <FormField
            id={id(name)}
            label={`${label} (optional)`}
            hint={hint}
            error={refused[name]}
        >
            {(described) => (
                <select
                    id={id(name)}
                    name={name}
                    value={data[name]}
                    onChange={(event) => setData(name, event.target.value)}
                    aria-invalid={refused[name] ? true : undefined}
                    aria-describedby={described}
                    className={selectClass}
                >
                    <option value="">No answer</option>
                    {options.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
            )}
        </FormField>
    );

    const short = (
        name: 'subject' | 'occasion',
        label: string,
        hint: string,
    ) => (
        <FormField
            id={id(name)}
            label={`${label} (optional)`}
            hint={hint}
            error={refused[name]}
        >
            {(described) => (
                <Input
                    id={id(name)}
                    name={name}
                    maxLength={limits.short}
                    value={data[name]}
                    onChange={(event) => setData(name, event.target.value)}
                    aria-invalid={refused[name] ? true : undefined}
                    aria-describedby={described}
                    className={controlClass}
                />
            )}
        </FormField>
    );

    return (
        <section
            aria-labelledby="commission-form-title"
            className="mt-4 flex flex-col gap-6 border-t border-border pt-8"
        >
            <div className="flex flex-col gap-3">
                <h2 id="commission-form-title" className="text-h3">
                    Ask for a commission
                </h2>
                <p className="text-body">
                    Tell Cornelia what you have in mind. Sending this costs
                    nothing and commits you to nothing: she writes back by
                    email, you agree the piece and the price together, and only
                    then does she send you a quote with a link to pay. She may
                    also decline a request.
                </p>
            </div>

            <form
                noValidate
                onSubmit={send}
                aria-labelledby="commission-form-title"
                data-test="commission-form"
                className="grid gap-6"
            >
                <FormAlert ref={alert} message={general} />

                <fieldset
                    id={id('piece')}
                    tabIndex={-1}
                    aria-describedby={
                        refused.piece ? `${id('piece')}-error` : undefined
                    }
                    className="grid gap-2"
                >
                    <legend className="text-body leading-snug font-semibold">
                        What kind of piece
                    </legend>
                    {refused.piece && (
                        <p
                            id={`${id('piece')}-error`}
                            className="text-body font-semibold text-destructive-foreground"
                        >
                            {refused.piece}
                        </p>
                    )}
                    <div className="grid gap-x-6 gap-y-1 sm:grid-cols-2">
                        {pieces.map((option) => (
                            <label
                                key={option.value}
                                className="flex min-h-11 items-center gap-3 text-body"
                            >
                                <input
                                    type="radio"
                                    name="piece"
                                    value={option.value}
                                    checked={data.piece === option.value}
                                    onChange={() =>
                                        setData('piece', option.value)
                                    }
                                    className={cn(
                                        'size-5 shrink-0 rounded-full accent-primary',
                                        focusRing,
                                    )}
                                />
                                {option.label}
                            </label>
                        ))}
                    </div>
                </fieldset>

                {short(
                    'subject',
                    'What should it show',
                    'An animal, a person’s pet, a place, a pattern.',
                )}

                {choice(
                    'size',
                    'About how big',
                    'A rough idea is enough.',
                    sizes,
                )}

                {short(
                    'occasion',
                    'Is it for an occasion or a place',
                    'A birthday, a memorial, a garden, a mantelpiece.',
                )}

                <FormField
                    id={id('needed_by')}
                    label="When do you need it (optional)"
                    hint="Leave this empty if there is no hurry."
                    error={refused.needed_by}
                >
                    {(described) => (
                        <Input
                            id={id('needed_by')}
                            name="needed_by"
                            type="date"
                            min={today}
                            value={data.needed_by}
                            onChange={(event) =>
                                setData('needed_by', event.target.value)
                            }
                            aria-invalid={refused.needed_by ? true : undefined}
                            aria-describedby={described}
                            className={cn(controlClass, 'w-fit')}
                        />
                    )}
                </FormField>

                {choice(
                    'budget',
                    'Your budget',
                    'Only so that Cornelia can suggest something that fits. The price is agreed with you later.',
                    budgets,
                )}

                <FormField
                    id={id('message')}
                    label="Tell Cornelia about it"
                    hint="What you imagine, who it is for, colours, anything that matters to you."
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

                <PhotosByEmail />

                <WhoFields
                    id={id}
                    values={data}
                    errors={refused}
                    limits={limits}
                    onChange={(field, value) => setData(field, value)}
                />

                <WithinUs
                    id={id('within_us')}
                    checked={data.within_us}
                    error={refused.within_us}
                    onChange={(checked) => setData('within_us', checked)}
                />

                <Trap
                    id={id('topic')}
                    value={data.topic}
                    onChange={(value) => setData('topic', value)}
                />

                <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <Button
                        type="submit"
                        size="lg"
                        disabled={processing}
                        className="text-small tracking-caps uppercase"
                    >
                        {processing ? 'Sending…' : 'Send request'}
                    </Button>
                    <p className="text-small text-muted-foreground">
                        Your name and email address are used only to answer you
                        about this request.
                    </p>
                </div>
            </form>
        </section>
    );
}
