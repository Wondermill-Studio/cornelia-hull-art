import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { ArtworkImage } from '@/components/site/artwork-image';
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
import { focusRing, MoreLink, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import type { PublicImage, PublicLink, PublicPageProps } from '@/types';

type SeriesRequestProps = PublicPageProps & {
    series: {
        title: string;
        href: string;
        image?: PublicImage;
        leadTime?: string;
        /** As the series' page writes it, while the shop is on. */
        price?: string;
    };
    /** The styles offered, each by the name the series' address gives it. */
    styles: { value: string; label: string }[];
    breadcrumbs: PublicLink[];
    form: {
        action: string;
        /** When this page's form was made, signed by the server. */
        started: string;
        /** The style chosen on the series' page, if one was. */
        style?: string | null;
        quantityMax: number;
        /** Her words above the note's box, or the site's own. */
        notePrompt: string;
        limits: { name: number; email: number; message: number };
        /** A request was just sent from this page. */
        sent: boolean;
        requestHref: string | null;
    };
};

type Fields = RequestFields & { style: string; quantity: string };

type FormErrors = Partial<Record<keyof Fields | 'form', string>>;

const fieldOrder = [
    'style',
    'quantity',
    'message',
    'name',
    'email',
    'within_us',
] as const;

/**
 * "Ask for one": the request for a piece from a series that Cornelia
 * agrees before anything is paid
 * (App\Http\Controllers\Site\SeriesRequestController). Nothing is priced
 * or paid here. The server checks everything; this page keeps what was
 * typed when a request is refused, moves to the first field that needs
 * attention, and says thank you once the request is stored.
 */
export default function SeriesRequest({
    series,
    styles,
    breadcrumbs,
    form,
}: SeriesRequestProps) {
    return (
        <article
            aria-labelledby="page-title"
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-8 pb-20 sm:px-10 lg:pt-12"
        >
            <nav
                aria-label="Breadcrumb"
                className="text-small text-muted-foreground"
            >
                <ol className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    {breadcrumbs.map((crumb) => (
                        <li
                            key={crumb.href}
                            className="flex items-center gap-2"
                        >
                            <SiteLink
                                href={crumb.href}
                                className={cn(
                                    'underline-offset-4 hover:underline',
                                    focusRing,
                                )}
                            >
                                {crumb.label}
                            </SiteLink>
                            <span aria-hidden="true">/</span>
                        </li>
                    ))}
                    <li aria-current="page">Ask for one</li>
                </ol>
            </nav>

            <h1 id="page-title" className="text-h1 text-balance">
                Ask for a piece from {series.title}
            </h1>

            <div
                data-test="asked-series"
                className="flex items-center gap-4 rounded-tile border border-border bg-card p-3 text-card-foreground sm:gap-5 sm:p-4"
            >
                {series.image && (
                    <div className="flex size-20 shrink-0 items-center justify-center sm:size-24">
                        <ArtworkImage
                            image={{ ...series.image, sizes: '96px' }}
                            fit="contain"
                        />
                    </div>
                )}
                <div className="flex min-w-0 flex-col gap-1">
                    <p className="text-body font-semibold wrap-anywhere">
                        <SiteLink
                            href={series.href}
                            className={cn(
                                'underline-offset-4 hover:underline',
                                focusRing,
                            )}
                        >
                            {series.title}
                        </SiteLink>
                    </p>
                    <p className="text-small text-muted-foreground">
                        {[
                            'Made by hand to order',
                            series.price,
                            series.leadTime,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </div>
            </div>

            {form.sent ? (
                <RequestThanks requestHref={form.requestHref}>
                    <MoreLink href={series.href}>
                        Back to {series.title}
                    </MoreLink>
                </RequestThanks>
            ) : (
                <RequestForm series={series} styles={styles} form={form} />
            )}
        </article>
    );
}

SeriesRequest.layout = publicPage();

function RequestForm({
    series,
    styles,
    form: { action, started, style, quantityMax, notePrompt, limits },
}: Pick<SeriesRequestProps, 'series' | 'styles' | 'form'>) {
    const ids = useId();
    const id = (name: string) => `series-request${ids}${name}`;
    const [refusals, setRefusals] = useState(0);
    const alert = useRef<HTMLDivElement>(null);
    const { data, setData, post, processing, errors } = useForm<Fields>({
        style: style ?? '',
        quantity: '1',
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

    return (
        <section
            aria-labelledby="series-request-title"
            className="flex flex-col gap-6"
        >
            <div className="flex flex-col gap-3">
                <h2 id="series-request-title" className="text-h3">
                    Tell Cornelia what you would like
                </h2>
                <p className="text-body">
                    Cornelia agrees each piece from this series with you before
                    anything is paid. Sending this request costs nothing and
                    commits you to nothing: she writes back by email, and if she
                    can make it she sends you a quote with a price and a link to
                    pay. She may also decline a request.
                </p>
            </div>

            <form
                noValidate
                onSubmit={send}
                aria-labelledby="series-request-title"
                data-test="series-request-form"
                className="grid gap-6"
            >
                <FormAlert ref={alert} message={general} />

                {styles.length > 0 && (
                    <FormField
                        id={id('style')}
                        label="Which style"
                        hint="Choose “Not sure yet” if you would like to talk it over."
                        error={refused.style}
                    >
                        {(described) => (
                            <select
                                id={id('style')}
                                name="style"
                                value={data.style}
                                onChange={(event) =>
                                    setData('style', event.target.value)
                                }
                                aria-invalid={refused.style ? true : undefined}
                                aria-describedby={described}
                                className={selectClass}
                            >
                                <option value="">Not sure yet</option>
                                {styles.map((choice) => (
                                    <option
                                        key={choice.value}
                                        value={choice.value}
                                    >
                                        {choice.label}
                                    </option>
                                ))}
                            </select>
                        )}
                    </FormField>
                )}

                <FormField
                    id={id('quantity')}
                    label="How many"
                    hint={`Each one is made by hand: up to ${quantityMax} in one request.`}
                    error={refused.quantity}
                >
                    {(described) => (
                        <Input
                            id={id('quantity')}
                            name="quantity"
                            type="number"
                            inputMode="numeric"
                            min={1}
                            max={quantityMax}
                            value={data.quantity}
                            onChange={(event) =>
                                setData('quantity', event.target.value)
                            }
                            aria-required="true"
                            aria-invalid={refused.quantity ? true : undefined}
                            aria-describedby={described}
                            className={cn(controlClass, 'w-24')}
                        />
                    )}
                </FormField>

                <FormField
                    id={id('message')}
                    label={
                        /\(optional\)\s*$/i.test(notePrompt)
                            ? notePrompt
                            : `${notePrompt} (optional)`
                    }
                    hint={`Anything Cornelia should know about what you would like from ${series.title}: colours, a name, who it is for.`}
                    error={refused.message}
                >
                    {(described) => (
                        <Textarea
                            id={id('message')}
                            name="message"
                            rows={5}
                            maxLength={limits.message}
                            value={data.message}
                            onChange={(event) =>
                                setData('message', event.target.value)
                            }
                            aria-invalid={refused.message ? true : undefined}
                            aria-describedby={described}
                            className="min-h-32 bg-background text-body md:text-body"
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
