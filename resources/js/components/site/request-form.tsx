import type { ReactNode } from 'react';
import { useEffect, useRef } from 'react';
import { FormField } from '@/components/site/form-field';
import { Panel } from '@/components/site/panel';
import { focusRing, MoreLink } from '@/components/site/site-link';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/**
 * What the two public request forms share (a piece from a series; a
 * commission): who is asking, the acknowledgement about shipping, the
 * field no person sees, the message about the form as a whole, and the
 * thanks afterwards. The server checks everything
 * (App\Http\Requests\Site\SendRequestForm).
 */

/** What every request form sends besides its own questions. */
export type RequestFields = {
    name: string;
    email: string;
    message: string;
    within_us: boolean;
    /** The field no person sees; left empty. */
    topic: string;
    started: string;
};

export const controlClass = 'h-11 bg-background text-body md:text-body';

/** A native choice, styled like the other controls of a public form. */
export const selectClass = cn(
    'h-11 w-full rounded-md border border-input bg-background px-3 text-body text-foreground',
    focusRing,
);

/** The message about the form as a whole; focused after a refusal that names no field. */
export function FormAlert({
    message,
    ref,
}: {
    message?: string;
    ref: React.Ref<HTMLDivElement>;
}) {
    return (
        <div
            ref={ref}
            role="alert"
            tabIndex={-1}
            className={cn(
                message &&
                    'rounded-tile border border-destructive p-4 text-body font-semibold text-destructive-foreground',
                focusRing,
            )}
        >
            {message}
        </div>
    );
}

/** Her name and the address Cornelia writes back to. */
export function WhoFields({
    id,
    values,
    errors,
    limits,
    onChange,
}: {
    id: (name: string) => string;
    values: Pick<RequestFields, 'name' | 'email'>;
    errors: Partial<Record<'name' | 'email', string>>;
    limits: { name: number; email: number };
    onChange: (field: 'name' | 'email', value: string) => void;
}) {
    return (
        <>
            <FormField id={id('name')} label="Your name" error={errors.name}>
                {(described) => (
                    <Input
                        id={id('name')}
                        name="name"
                        autoComplete="name"
                        maxLength={limits.name}
                        value={values.name}
                        onChange={(event) =>
                            onChange('name', event.target.value)
                        }
                        aria-required="true"
                        aria-invalid={errors.name ? true : undefined}
                        aria-describedby={described}
                        className={controlClass}
                    />
                )}
            </FormField>

            <FormField
                id={id('email')}
                label="Your email address"
                hint="Cornelia writes back to this address, and a quote would be sent to it."
                error={errors.email}
            >
                {(described) => (
                    <Input
                        id={id('email')}
                        name="email"
                        type="email"
                        autoComplete="email"
                        maxLength={limits.email}
                        value={values.email}
                        onChange={(event) =>
                            onChange('email', event.target.value)
                        }
                        aria-required="true"
                        aria-invalid={errors.email ? true : undefined}
                        aria-describedby={described}
                        className={controlClass}
                    />
                )}
            </FormField>
        </>
    );
}

/** "Cornelia sends within the United States only": ticked to go on. */
export function WithinUs({
    id,
    checked,
    error,
    onChange,
}: {
    id: string;
    checked: boolean;
    error?: string;
    onChange: (checked: boolean) => void;
}) {
    const errorId = error ? `${id}-error` : undefined;

    return (
        <div className="grid gap-2">
            {error && (
                <p
                    id={errorId}
                    className="text-body font-semibold text-destructive-foreground"
                >
                    {error}
                </p>
            )}
            <div className="flex items-start gap-3">
                <input
                    id={id}
                    name="within_us"
                    type="checkbox"
                    checked={checked}
                    onChange={(event) => onChange(event.target.checked)}
                    aria-required="true"
                    aria-invalid={error ? true : undefined}
                    aria-describedby={errorId}
                    className={cn(
                        'mt-1 size-5 shrink-0 rounded-sm accent-primary',
                        focusRing,
                    )}
                />
                <label htmlFor={id} className="text-body">
                    I understand that Cornelia sends within the United States
                    only.
                </label>
            </div>
        </div>
    );
}

/**
 * Not for people: hidden from sight, the keyboard and assistive
 * technology. Only a program fills it in.
 */
export function Trap({
    id,
    value,
    onChange,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
}) {
    return (
        <div aria-hidden="true" className="sr-only">
            <label htmlFor={id}>Leave this field empty</label>
            <input
                id={id}
                name="topic"
                type="text"
                tabIndex={-1}
                autoComplete="off"
                value={value}
                onChange={(event) => onChange(event.target.value)}
            />
        </div>
    );
}

/** That photographs go by email, later: said on both forms (D-164). */
export function PhotosByEmail() {
    return (
        <p className="text-small text-muted-foreground">
            Photographs cannot be sent through this form. If a picture would
            help, of an animal or a place, say so here and send it by email once
            Cornelia has written back to you.
        </p>
    );
}

/** After a request was sent: what happens next, and the way to its own page. */
export function RequestThanks({
    requestHref,
    children,
}: {
    /** The request's own page; absent when nothing was stored. */
    requestHref: string | null;
    /** Further links (back to the series, the gallery). */
    children?: ReactNode;
}) {
    const heading = useRef<HTMLHeadingElement>(null);

    // The page did not change, so say what happened where the form was.
    useEffect(() => {
        heading.current?.focus();
    }, []);

    return (
        <Panel asChild variant="solid" className="mt-4 p-6 sm:p-8 lg:p-10">
            <section
                aria-labelledby="request-thanks"
                role="status"
                data-test="request-thanks"
                className="flex flex-col gap-4"
            >
                <h2
                    id="request-thanks"
                    ref={heading}
                    tabIndex={-1}
                    className={cn('text-h3', focusRing)}
                >
                    Thank you. Your request has been sent.
                </h2>
                <p className="text-body text-muted-foreground">
                    Cornelia will read it and write back to you by email, at the
                    address you gave. Nothing is paid, and nothing is owed,
                    unless you later accept a quote from her. An email saying
                    that your request arrived should reach you shortly; if it
                    does not, your request is with her all the same.
                </p>
                <p className="text-body text-muted-foreground">
                    If you have photographs that would help her, send them by
                    email when she writes to you.
                </p>
                <div className="flex flex-wrap gap-x-7 gap-y-2">
                    {requestHref && (
                        <MoreLink href={requestHref}>
                            See where your request stands
                        </MoreLink>
                    )}
                    {children}
                </div>
            </section>
        </Panel>
    );
}
