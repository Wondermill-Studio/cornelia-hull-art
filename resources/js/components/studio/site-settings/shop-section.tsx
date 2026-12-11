import { Field } from '@/components/studio';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/** The shop's settings as the form holds them. */
export type ShopValues = {
    enabled: boolean;
    /** In dollars, as she types it. */
    shippingRate: string;
    shippingPage: number | null;
    returnsPage: number | null;
    privacyPage: number | null;
    /** Whether the Commissions page and its request form are on the site. */
    commissions: boolean;
    /** Whether made to order is offered: its pages are on the site only then. */
    madeToOrder: boolean;
};

export type ShopChecks = {
    /** Why the shop cannot be on, as things are saved now. */
    blocking: string[];
    /** Worth pointing out, without refusing. */
    advice: string[];
    /** Whether the three policy pages are required here, or only advised. */
    policiesRequired: boolean;
};

type PolicyField = 'shippingPage' | 'returnsPage' | 'privacyPage';

/** Where each of the shop's settings sits, for its message to lead there. */
export const SHOP_FIELD_IDS = {
    shop_enabled: 'site-shop-off',
    shipping_rate: 'site-shipping-rate',
    shipping_policy_page: 'site-shipping-page',
    returns_policy_page: 'site-returns-page',
    privacy_policy_page: 'site-privacy-page',
    commissions_enabled: 'site-commissions-off',
    made_to_order_enabled: 'site-made-to-order-off',
} as const;

const policies: {
    field: PolicyField;
    name: keyof typeof SHOP_FIELD_IDS;
    label: string;
}[] = [
    {
        field: 'shippingPage',
        name: 'shipping_policy_page',
        label: 'Shipping page',
    },
    {
        field: 'returnsPage',
        name: 'returns_policy_page',
        label: 'Returns page',
    },
    {
        field: 'privacyPage',
        name: 'privacy_policy_page',
        label: 'Privacy page',
    },
];

/**
 * The shop's part of Site settings: on or off, the flat shipping rate,
 * which of her pages explain shipping, returns and privacy, whether made
 * to order is offered, and whether commission requests are taken. Saved with the
 * rest of the form by its one Save. The server decides whether the shop
 * may be on (App\Shop\ShopReadiness) and says why not.
 */
export function ShopSection({
    values,
    saved,
    pages,
    checks,
    errors,
    onChange,
}: {
    values: ShopValues;
    /** What is saved now. */
    saved: ShopValues;
    /** Her pages that are on the site. */
    pages: { id: number; title: string }[];
    checks: ShopChecks;
    errors: Record<string, string>;
    onChange: <K extends keyof ShopValues>(
        key: K,
        value: ShopValues[K],
    ) => void;
}) {
    const turningOn = values.enabled && !saved.enabled;
    const turningOff = !values.enabled && saved.enabled;
    const stateError = errors.shop_enabled;

    return (
        <section
            aria-labelledby="shop-heading"
            className="max-w-2xl space-y-6"
            data-test="shop-settings"
        >
            <div className="space-y-2">
                <h2 id="shop-heading" className="text-2xl font-semibold">
                    Shop
                </h2>
                <p className="text-base text-muted-foreground">
                    Whether visitors can buy from your site, what shipping
                    costs, and which of your pages explain shipping, returns and
                    privacy.
                </p>
            </div>

            <fieldset
                data-slot="studio-field"
                data-invalid={stateError ? true : undefined}
                aria-describedby={
                    stateError ? 'site-shop-error' : 'site-shop-hint'
                }
                className={cn(
                    'grid gap-2',
                    stateError && 'border-l-4 border-destructive pl-4',
                )}
            >
                <legend className="mb-2 text-base leading-snug font-semibold">
                    Is the shop open?
                </legend>
                <p
                    id="site-shop-hint"
                    className="text-base text-muted-foreground"
                >
                    While it is off, your site shows no prices and nothing can
                    be bought. While it is on, every piece that is for sale at a
                    set price shows its price and can be bought.
                </p>
                {stateError && (
                    <p
                        id="site-shop-error"
                        className="text-base font-medium text-destructive-foreground"
                    >
                        {stateError}
                    </p>
                )}
                <div className="grid gap-2 sm:grid-cols-2">
                    {(
                        [
                            [false, 'Off'],
                            [true, 'On'],
                        ] as const
                    ).map(([state, label]) => (
                        <label
                            key={label}
                            className={cn(
                                'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                                values.enabled === state &&
                                    'border-primary bg-accent',
                            )}
                        >
                            <input
                                id={
                                    state
                                        ? 'site-shop-on'
                                        : SHOP_FIELD_IDS.shop_enabled
                                }
                                type="radio"
                                name="shop_enabled"
                                checked={values.enabled === state}
                                aria-invalid={stateError ? true : undefined}
                                onChange={() => onChange('enabled', state)}
                                className="size-5 shrink-0 accent-primary"
                            />
                            <span>{label}</span>
                        </label>
                    ))}
                </div>

                <div role="status" className="grid gap-2 text-base">
                    {turningOn && (
                        <p data-test="shop-warning" className="font-medium">
                            When you save, your prices appear on the site at
                            once and visitors can buy and pay. Check your
                            prices, your shipping rate and the three pages below
                            first.
                        </p>
                    )}
                    {turningOff && (
                        <p data-test="shop-warning" className="font-medium">
                            When you save, every price and the cart disappear
                            from the site at once. Orders already made are kept,
                            and a buyer who is at the payment page can still
                            finish paying.
                        </p>
                    )}
                </div>

                {[...checks.blocking, ...checks.advice].length > 0 && (
                    <ul
                        data-test="shop-checks"
                        className="grid gap-1 text-base text-muted-foreground"
                    >
                        {checks.blocking.map((reason) => (
                            <li key={reason}>{reason}</li>
                        ))}
                        {checks.advice.map((reason) => (
                            <li key={reason}>{reason}</li>
                        ))}
                    </ul>
                )}
            </fieldset>

            <div className="max-w-xs">
                <Field
                    id={SHOP_FIELD_IDS.shipping_rate}
                    label="Shipping, one rate for every order"
                    hint="In dollars, without the $ sign, such as 15 or 12.50. It is added once to each order, whatever is in it. Leave it empty to charge nothing for shipping."
                    error={errors.shipping_rate}
                    optional
                >
                    <Input
                        name="shipping_rate"
                        value={values.shippingRate}
                        inputMode="decimal"
                        autoComplete="off"
                        maxLength={20}
                        onChange={(event) =>
                            onChange('shippingRate', event.target.value)
                        }
                    />
                </Field>
            </div>

            <div className="space-y-2">
                <h3 className="text-xl font-semibold">
                    Shipping, returns and privacy pages
                </h3>
                <p className="text-base text-muted-foreground">
                    {pages.length > 0
                        ? `Choose which of your pages explains each. Buyers are shown a link to each one in their cart and with their order. ${checks.policiesRequired ? 'The shop cannot be on without all three.' : 'A page you do not choose is simply not linked.'}`
                        : 'You have no pages on your site to choose from yet. Write them under Pages and put them on the site, then choose them here.'}
                </p>
            </div>

            {policies.map(({ field, name, label }) => (
                <Field
                    key={field}
                    id={SHOP_FIELD_IDS[name]}
                    label={label}
                    error={errors[name]}
                    optional={!checks.policiesRequired}
                >
                    <select
                        name={name}
                        value={values[field] ?? ''}
                        onChange={(event) =>
                            onChange(
                                field,
                                event.target.value === ''
                                    ? null
                                    : Number(event.target.value),
                            )
                        }
                        className="h-11 w-full rounded-md border border-input bg-background px-3 text-base focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <option value="">None chosen</option>
                        {pages.map((page) => (
                            <option key={page.id} value={page.id}>
                                {page.title}
                            </option>
                        ))}
                    </select>
                </Field>
            ))}

            <fieldset
                data-slot="studio-field"
                data-invalid={errors.made_to_order_enabled ? true : undefined}
                aria-describedby="site-made-to-order-hint"
                className={cn(
                    'grid gap-2',
                    errors.made_to_order_enabled &&
                        'border-l-4 border-destructive pl-4',
                )}
            >
                <legend className="mb-2 text-xl font-semibold">
                    Offer made to order
                </legend>
                <p
                    id="site-made-to-order-hint"
                    className="text-base text-muted-foreground"
                >
                    While this is on, your site has a Made to order page with
                    every series you have put on the site, and the menu leads to
                    it. If no series is on the site, the menu has no link, and
                    someone who comes to the page by its address is told that
                    nothing is being made to order just now. While this is off,
                    that page and every series’ page are not on your site, and
                    nothing from a series can be ordered or asked for. Your
                    series stay as they are in the studio, and orders and quotes
                    you already have are not changed. This does not depend on
                    the shop being open: with the shop off, series are shown
                    without prices.
                </p>
                {errors.made_to_order_enabled && (
                    <p className="text-base font-medium text-destructive-foreground">
                        {errors.made_to_order_enabled}
                    </p>
                )}
                <OffOrOn
                    name="made_to_order_enabled"
                    offId={SHOP_FIELD_IDS.made_to_order_enabled}
                    onId="site-made-to-order-on"
                    value={values.madeToOrder}
                    onChange={(state) => onChange('madeToOrder', state)}
                />
            </fieldset>

            <fieldset
                data-slot="studio-field"
                data-invalid={errors.commissions_enabled ? true : undefined}
                aria-describedby="site-commissions-hint"
                className={cn(
                    'grid gap-2',
                    errors.commissions_enabled &&
                        'border-l-4 border-destructive pl-4',
                )}
            >
                <legend className="mb-2 text-xl font-semibold">
                    Take commission requests
                </legend>
                <p
                    id="site-commissions-hint"
                    className="text-base text-muted-foreground"
                >
                    While this is on, your site has a Commissions page with a
                    form for asking you to make an individual piece. Requests
                    arrive under Requests in the studio, and you get an email.
                    Nothing is paid until you send a quote. Write your own words
                    for the page under Pages. This does not depend on the shop
                    being open, but a quote can only be sent while it is.
                </p>
                {errors.commissions_enabled && (
                    <p className="text-base font-medium text-destructive-foreground">
                        {errors.commissions_enabled}
                    </p>
                )}
                <OffOrOn
                    name="commissions_enabled"
                    offId={SHOP_FIELD_IDS.commissions_enabled}
                    onId="site-commissions-on"
                    value={values.commissions}
                    onChange={(state) => onChange('commissions', state)}
                />
            </fieldset>
        </section>
    );
}

/**
 * The two answers of a setting that is either off or on, as the shop's
 * own are drawn above: Off first, then On, each a whole row to press.
 */
function OffOrOn({
    name,
    offId,
    onId,
    value,
    onChange,
}: {
    /** The name the server knows the setting by. */
    name: string;
    /** The `id` of "Off": where a message about the setting leads. */
    offId: string;
    onId: string;
    value: boolean;
    onChange: (state: boolean) => void;
}) {
    return (
        <div className="grid gap-2 sm:grid-cols-2">
            {(
                [
                    [false, 'Off'],
                    [true, 'On'],
                ] as const
            ).map(([state, label]) => (
                <label
                    key={label}
                    className={cn(
                        'flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-input px-4 py-2 text-base has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
                        value === state && 'border-primary bg-accent',
                    )}
                >
                    <input
                        id={state ? onId : offId}
                        type="radio"
                        name={name}
                        checked={value === state}
                        onChange={() => onChange(state)}
                        className="size-5 shrink-0 accent-primary"
                    />
                    <span>{label}</span>
                </label>
            ))}
        </div>
    );
}
