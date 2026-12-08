import { router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { Panel } from '@/components/site/panel';
import { focusRing, SiteLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { publicPage } from '@/layouts/public-layout';
import { cn } from '@/lib/utils';
import { useIsLeavingPage, useOwnPage } from '@/motion';
import type { PublicPageProps } from '@/types';

type Buyer = {
    name: string;
    email: string;
    line1: string;
    line2: string;
    city: string;
    state: string;
    postal_code: string;
};

type FakeGatewayProps = PublicPageProps & {
    checkout: {
        order: string;
        lines: { title: string; quantity: number; amount: string }[];
        subtotal: string;
        shipping: string;
        total: string;
        open: boolean;
        paid: boolean;
    };
    /** A buyer who does not exist, to start from. */
    buyer: Buyer;
    action: string;
    orderHref: string;
    cartHref: string;
};

const fields: [keyof Buyer, string][] = [
    ['name', 'Name'],
    ['email', 'Email address'],
    ['line1', 'Address'],
    ['line2', 'Address, second line (optional)'],
    ['city', 'City'],
    ['state', 'State'],
    ['postal_code', 'ZIP code'],
];

/** Another made-up address, to see an order sent somewhere else. */
const elsewhere: Buyer = {
    name: 'Grace Sample',
    email: 'grace.sample@example.com',
    line1: '22 Sample Avenue',
    line2: 'Apartment 3',
    city: 'Sampleton',
    state: 'OR',
    postal_code: '00001',
};

const linkStyle = cn('text-link underline-offset-4 hover:underline', focusRing);

/**
 * FAKE. The fake gateway's payment page, for development and the browser
 * tests (App\Http\Controllers\Shop\FakeGatewayController): it stands where
 * the payment provider's own page will stand. No money moves, and it does
 * not exist in production.
 */
export default function FakeGateway({
    checkout,
    buyer,
    action,
    orderHref,
    cartHref,
}: FakeGatewayProps) {
    const ids = useId();
    const errors = useOwnPage().props.errors as
        | Partial<Record<keyof Buyer | 'action', string>>
        | undefined;
    const leaving = useIsLeavingPage();
    const [typed, setTyped] = useState(buyer);
    const [busy, setBusy] = useState(false);

    const press = (what: string) => {
        if (busy || leaving) {
            return;
        }

        router.post(
            action,
            { ...typed, action: what },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <article
            aria-labelledby="page-title"
            className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-5 pt-12 pb-20 sm:px-10 lg:pt-20"
        >
            <h1 id="page-title" className="text-h2 text-balance">
                TEST PAYMENT PAGE — no money moves
            </h1>
            <p className="text-body text-muted-foreground">
                This page stands in for the payment provider while the shop is
                being built and tested. Nothing typed here is a real payment and
                nothing is charged. Use made-up details only.
            </p>

            <Panel asChild variant="solid" className="p-6 sm:p-8 lg:p-8">
                <section
                    aria-labelledby="fake-order"
                    className="flex flex-col gap-3 text-body"
                >
                    <h2 id="fake-order" className="text-h4">
                        Order {checkout.order}
                    </h2>
                    <ul className="flex flex-col gap-1">
                        {checkout.lines.map((line, index) => (
                            <li
                                key={index}
                                className="flex flex-wrap justify-between gap-x-4"
                            >
                                <span className="wrap-anywhere">
                                    {line.quantity > 1
                                        ? `${line.quantity} × `
                                        : ''}
                                    {line.title}
                                </span>
                                <span>{line.amount}</span>
                            </li>
                        ))}
                    </ul>
                    <dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-1 border-t border-border pt-3">
                        <dt className="text-muted-foreground">Subtotal</dt>
                        <dd className="text-right">{checkout.subtotal}</dd>
                        <dt className="text-muted-foreground">Shipping</dt>
                        <dd className="text-right">{checkout.shipping}</dd>
                        <dt className="font-semibold">To pay</dt>
                        <dd
                            data-test="fake-total"
                            className="text-right font-semibold"
                        >
                            {checkout.total}
                        </dd>
                    </dl>
                </section>
            </Panel>

            <p
                role="alert"
                className="text-body font-semibold text-destructive-foreground"
            >
                {errors?.action}
            </p>

            {checkout.open ? (
                <form
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();
                        press('pay');
                    }}
                    className="grid gap-5"
                >
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-h4">A made-up buyer</h2>
                        <button
                            type="button"
                            onClick={() => setTyped(elsewhere)}
                            className={cn(
                                'cursor-pointer text-small',
                                linkStyle,
                            )}
                        >
                            Use another made-up address
                        </button>
                    </div>

                    {fields.map(([name, label]) => (
                        <div key={name} className="grid gap-2">
                            <Label
                                htmlFor={`${ids}${name}`}
                                className="text-body leading-snug font-semibold"
                            >
                                {label}
                            </Label>
                            {errors?.[name] && (
                                <p
                                    id={`${ids}${name}-error`}
                                    className="text-body font-semibold text-destructive-foreground"
                                >
                                    {errors[name]}
                                </p>
                            )}
                            <Input
                                id={`${ids}${name}`}
                                name={name}
                                type={name === 'email' ? 'email' : 'text'}
                                autoComplete="off"
                                value={typed[name]}
                                onChange={(event) =>
                                    setTyped((now) => ({
                                        ...now,
                                        [name]: event.target.value,
                                    }))
                                }
                                aria-invalid={errors?.[name] ? true : undefined}
                                aria-describedby={
                                    errors?.[name]
                                        ? `${ids}${name}-error`
                                        : undefined
                                }
                                className="h-11 bg-background text-body md:text-body"
                            />
                        </div>
                    ))}
                    <p className="text-small text-muted-foreground">
                        Country: United States (the only one orders are sent
                        to).
                    </p>

                    <div className="flex flex-wrap gap-3">
                        <Button
                            type="submit"
                            size="lg"
                            disabled={busy}
                            className="text-small tracking-caps uppercase"
                        >
                            Pay {checkout.total} (test)
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            disabled={busy}
                            onClick={() => press('leave')}
                            className="text-small tracking-caps uppercase"
                        >
                            Leave without paying
                        </Button>
                    </div>

                    <section
                        aria-labelledby="fake-wrong"
                        className="flex flex-col gap-3 border-t border-border pt-5"
                    >
                        <h2 id="fake-wrong" className="text-h4">
                            Things that go wrong
                        </h2>
                        <ul className="flex flex-col gap-3 text-small text-muted-foreground">
                            {(
                                [
                                    [
                                        'pay-lose-message',
                                        'Pay, but lose the message',
                                        'Paid, and the shop is never told: the order’s page has to find out by asking.',
                                    ],
                                    [
                                        'pay-wrong-amount',
                                        'Pay a wrong amount',
                                        'The provider states a total that is not the order’s. The shop must not call that paid.',
                                    ],
                                    [
                                        'pay-late',
                                        'Pay in the last moment',
                                        'A payment that is allowed although the page’s closing time has passed.',
                                    ],
                                    [
                                        'expire',
                                        'Let the page run out',
                                        'The page closes unpaid, and what the order held is given back.',
                                    ],
                                ] as const
                            ).map(([what, label, explanation]) => (
                                <li
                                    key={what}
                                    className="flex flex-wrap items-center gap-x-4 gap-y-1"
                                >
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => press(what)}
                                    >
                                        {label}
                                    </Button>
                                    <span className="min-w-0 flex-1 basis-60">
                                        {explanation}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                </form>
            ) : (
                <div className="flex flex-col gap-3 text-body">
                    <p data-test="fake-closed">
                        {checkout.paid
                            ? 'This test payment page has been paid.'
                            : 'This test payment page is closed.'}
                    </p>
                    <SiteLink href={orderHref} native className={linkStyle}>
                        Go to the order
                    </SiteLink>
                    <SiteLink href={cartHref} native className={linkStyle}>
                        Go to the cart
                    </SiteLink>
                </div>
            )}
        </article>
    );
}

FakeGateway.layout = publicPage();
