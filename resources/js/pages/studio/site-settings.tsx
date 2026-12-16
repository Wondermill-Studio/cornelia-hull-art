import { Head, router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { ActionBar, Field, PageHeader, SaveState } from '@/components/studio';
import { DecisionDialog } from '@/components/studio/decision-dialog';
import { CollectionsSection } from '@/components/studio/site-settings/collections-section';
import { ShopSection } from '@/components/studio/site-settings/shop-section';
import type {
    ShopChecks,
    ShopValues,
} from '@/components/studio/site-settings/shop-section';
import { ThemePicker } from '@/components/studio/site-settings/theme-picker';
import { SubjectsSection } from '@/components/studio/site-settings/subjects-section';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';
import { NOT_CONFIRMED, submission } from '@/lib/submission';
import { update } from '@/routes/studio/site-settings';
import type {
    CollectionRow,
    ShownCollectionRow,
    SubjectRow,
    ThemeChoice,
} from '@/types';

type Settings = {
    theme: string;
    /** For devices set to dark; empty when they see the same as everyone. */
    darkTheme: string;
    homeHeadline: string;
    homeText: string;
    contactEmail: string;
};

type Props = {
    /** What is saved now. */
    settings: Settings;
    /** The shop's settings as saved now. */
    shop: ShopValues;
    /** Her pages that are on the site, to choose the policy pages from. */
    policyPages: { id: number; title: string }[];
    shopChecks: ShopChecks;
    themes: ThemeChoice[];
    canPreview: boolean;
    /** The server's limits (App\Enums\SettingKey), the one source for each. */
    limits: {
        homeHeadline: number;
        homeText: number;
        contactEmail: number;
        subjectName: number;
        collectionName: number;
    };
    collections: ShownCollectionRow[];
    removedCollections: CollectionRow[];
    subjects: SubjectRow[];
    removedSubjects: SubjectRow[];
};

/** Where each setting's message leads. */
const FIELD_IDS = {
    theme: 'site-theme',
    dark_theme: 'site-dark-theme',
    home_headline: 'site-home-headline',
    home_text: 'site-home-text',
    contact_email: 'site-contact-email',
} as const;

/**
 * The parts of the page by how they are saved, for the links at its top.
 * Each id is the heading (or the group) the link leads to.
 */
const PARTS = [
    {
        saved: 'Saved with “Save changes”',
        links: [
            ['site-look', 'The look'],
            ['home-words-heading', 'Words on the home page'],
            ['contact-heading', 'Contact email'],
            ['shop-heading', 'Shop'],
        ],
    },
    {
        saved: 'Saved at once',
        links: [
            ['collections-heading', 'Collections'],
            ['subjects-heading', 'Subjects'],
        ],
    },
] as const;

/**
 * To a part of the page: it is brought to the top of the window and takes
 * the keyboard, so reading and tabbing go on from there. The address stays
 * as it is, so Back still leaves the page (and asks about unsaved changes)
 * rather than stepping between its parts.
 */
function goToPart(id: string): void {
    const part = document.getElementById(id);

    if (!part) {
        return;
    }

    if (!part.hasAttribute('tabindex')) {
        part.setAttribute('tabindex', '-1');
    }

    // A pixel to spare above it. A part's place down the page is not
    // always a whole pixel, and the window scrolls by whole ones: brought
    // exactly to the edge, a heading could lose a sliver of its top.
    part.style.scrollMarginTop = '1px';
    part.scrollIntoView({ block: 'start' });
    part.focus({ preventScroll: true });
}

/** "3:42 pm" */
function clockTime(date: Date): string {
    return new Intl.DateTimeFormat('en-GB', {
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
    }).format(date);
}

/**
 * Site settings: the look of the site, the words on the home page, the
 * contact email and the shop, kept together with one "Save changes", then
 * the gallery's collections and subjects, which change at once. The page is
 * long, so it opens with links to its parts, grouped by how each is saved,
 * and a rule with a sentence marks where the second way of saving begins.
 *
 * Settings are a small plain form, not a record in the save queue
 * (useRecordSaver): nothing here autosaves, there is no draft and no
 * published copy to protect, and one explicit Save with a question on the way
 * out is all she needs. The question is useUnsavedChangesGuard().
 */
export default function SiteSettings({
    settings,
    shop,
    policyPages,
    shopChecks,
    themes,
    canPreview,
    limits,
    collections,
    removedCollections,
    subjects,
    removedSubjects,
}: Props) {
    const [values, setValues] = useState<Settings>(settings);
    const [shopValues, setShopValues] = useState<ShopValues>(shop);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [savedAt, setSavedAt] = useState<string | null>(null);
    // The answer did not confirm the save (lib/submission.ts): what she
    // typed stays, and she is asked to try again.
    const [unconfirmed, setUnconfirmed] = useState(false);
    const form = useRef<HTMLFormElement>(null);

    const dirty =
        values.theme !== settings.theme ||
        values.darkTheme !== settings.darkTheme ||
        values.homeHeadline !== settings.homeHeadline ||
        values.homeText !== settings.homeText ||
        values.contactEmail !== settings.contactEmail ||
        shopValues.enabled !== shop.enabled ||
        shopValues.shippingRate !== shop.shippingRate ||
        shopValues.shippingPage !== shop.shippingPage ||
        shopValues.returnsPage !== shop.returnsPage ||
        shopValues.privacyPage !== shop.privacyPage ||
        shopValues.commissions !== shop.commissions ||
        shopValues.madeToOrder !== shop.madeToOrder;
    const leaving = useUnsavedChangesGuard(dirty);

    // When a save is refused, take her to the first thing to put right.
    useEffect(() => {
        if (Object.keys(errors).length > 0) {
            form.current
                ?.querySelector<HTMLElement>('[aria-invalid="true"]')
                ?.focus();
        }
    }, [errors]);

    const chosen = themes.find((theme) => theme.slug === values.theme);
    const failed = dirty && (unconfirmed || Object.keys(errors).length > 0);

    const change = <K extends keyof Settings>(key: K, value: Settings[K]) => {
        setValues((current) => ({ ...current, [key]: value }));
        setSavedAt(null);
        setUnconfirmed(false);
    };

    const changeShop = <K extends keyof ShopValues>(
        key: K,
        value: ShopValues[K],
    ) => {
        setShopValues((current) => ({ ...current, [key]: value }));
        setSavedAt(null);
        setUnconfirmed(false);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        const sent = submission();

        router.put(
            update.url(),
            {
                theme: values.theme,
                dark_theme: values.darkTheme,
                home_headline: values.homeHeadline,
                home_text: values.homeText,
                contact_email: values.contactEmail,
                shop_enabled: shopValues.enabled,
                shipping_rate: shopValues.shippingRate,
                shipping_policy_page: shopValues.shippingPage,
                returns_policy_page: shopValues.returnsPage,
                privacy_policy_page: shopValues.privacyPage,
                commissions_enabled: shopValues.commissions,
                made_to_order_enabled: shopValues.madeToOrder,
            },
            {
                errorBag: 'settings',
                headers: sent.headers,
                preserveScroll: true,
                onStart: () => {
                    setSaving(true);
                    setErrors({});
                    setUnconfirmed(false);
                },
                onFinish: () => setSaving(false),
                onError: setErrors,
                onSuccess: (page) => {
                    // No errors arrived, but that alone is no proof it was
                    // saved: keep her typing unless the server said so.
                    if (!sent.confirmed()) {
                        setUnconfirmed(true);
                        toast.error(NOT_CONFIRMED);

                        return;
                    }

                    // Show what the server kept: it trims and tidies.
                    setValues(page.props.settings as Settings);
                    setShopValues(page.props.shop as ShopValues);
                    setSavedAt(clockTime(new Date()));
                    toast.success('Your site settings are saved.');
                },
            },
        );
    };

    return (
        <>
            <Head title="Site settings" />

            <PageHeader
                title="Site settings"
                description="The default look of your site, the words on its home page, where messages go, and your shop."
            />

            <nav
                aria-label="On this page"
                data-slot="settings-parts"
                className="mb-10 grid max-w-3xl gap-x-8 gap-y-4 text-base sm:grid-cols-[auto_1fr]"
            >
                {PARTS.map((group) => (
                    <div key={group.saved} className="contents">
                        <p className="self-center font-semibold">
                            {group.saved}
                        </p>
                        <ul className="flex flex-wrap gap-x-5">
                            {group.links.map(([id, label]) => (
                                <li key={id}>
                                    <a
                                        href={`#${id}`}
                                        onClick={(event) => {
                                            event.preventDefault();
                                            goToPart(id);
                                        }}
                                        className="inline-flex min-h-11 items-center rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                                    >
                                        {label}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </div>
                ))}
            </nav>

            <form
                ref={form}
                onSubmit={save}
                noValidate
                className="space-y-12"
                data-test="site-settings-form"
            >
                <ThemePicker
                    themes={themes}
                    value={values.theme}
                    onChange={(slug) => change('theme', slug)}
                    saved={settings.theme}
                    canPreview={canPreview}
                    error={errors.theme}
                />

                <div className="max-w-2xl">
                    <Field
                        id={FIELD_IDS.dark_theme}
                        label="For devices set to dark"
                        hint="Many people keep their phone or computer in dark mode. The first time they come, they can be shown a dark look instead of your default. As soon as a visitor chooses a look, theirs is the one they see."
                        error={errors.dark_theme}
                    >
                        <select
                            name="dark_theme"
                            value={values.darkTheme}
                            onChange={(event) =>
                                change('darkTheme', event.target.value)
                            }
                            className="h-11 w-full rounded-md border border-input bg-background px-3 text-base focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none"
                        >
                            <option value="">The same look as everyone</option>
                            {themes
                                .filter((theme) => theme.scheme === 'dark')
                                .map((theme) => (
                                    <option key={theme.slug} value={theme.slug}>
                                        {theme.name}
                                    </option>
                                ))}
                        </select>
                    </Field>
                </div>

                <section
                    aria-labelledby="home-words-heading"
                    className="max-w-2xl space-y-6"
                >
                    <div className="space-y-2">
                        <h2
                            id="home-words-heading"
                            className="text-2xl font-semibold"
                        >
                            Words on the home page
                        </h2>
                        <p className="text-base text-muted-foreground">
                            What visitors read first, at the top of your home
                            page.
                        </p>
                    </div>

                    <Field
                        id={FIELD_IDS.home_headline}
                        label="Headline"
                        optional
                        hint={
                            <>
                                Up to {limits.homeHeadline} characters. Leave it
                                empty to use the headline that goes with each
                                look (for your default: “{chosen?.headline}”).
                            </>
                        }
                        error={errors.home_headline}
                    >
                        <Input
                            name="home_headline"
                            value={values.homeHeadline}
                            maxLength={limits.homeHeadline}
                            placeholder={chosen?.headline}
                            autoComplete="off"
                            onChange={(event) =>
                                change('homeHeadline', event.target.value)
                            }
                        />
                    </Field>

                    <Field
                        id={FIELD_IDS.home_text}
                        label="A few words under the headline"
                        optional
                        hint={`Plain text, up to ${limits.homeText} characters. Leave it empty to show nothing.`}
                        error={errors.home_text}
                    >
                        <Textarea
                            name="home_text"
                            rows={5}
                            value={values.homeText}
                            maxLength={limits.homeText}
                            onChange={(event) =>
                                change('homeText', event.target.value)
                            }
                        />
                    </Field>
                </section>

                <section
                    aria-labelledby="contact-heading"
                    className="max-w-2xl space-y-6"
                >
                    <div className="space-y-2">
                        <h2
                            id="contact-heading"
                            className="text-2xl font-semibold"
                        >
                            Contact email
                        </h2>
                    </div>

                    <Field
                        id={FIELD_IDS.contact_email}
                        label="Your email address for messages"
                        optional
                        hint="Questions about your work, and the emails that tell you about orders and requests, are sent to this address."
                        error={errors.contact_email}
                    >
                        <Input
                            type="email"
                            name="contact_email"
                            value={values.contactEmail}
                            maxLength={limits.contactEmail}
                            autoComplete="email"
                            onChange={(event) =>
                                change('contactEmail', event.target.value)
                            }
                        />
                    </Field>
                </section>

                <ShopSection
                    values={shopValues}
                    saved={shop}
                    pages={policyPages}
                    checks={shopChecks}
                    errors={errors}
                    onChange={changeShop}
                />

                <ActionBar
                    label="Saving your site settings"
                    status={
                        <SaveState
                            status={
                                saving
                                    ? 'saving'
                                    : failed
                                      ? 'failed'
                                      : dirty
                                        ? 'unsaved'
                                        : 'saved'
                            }
                            detail={
                                failed && unconfirmed
                                    ? 'Your changes are still here. Press “Save changes” again.'
                                    : failed
                                      ? 'Look for the message above.'
                                      : !dirty && savedAt
                                        ? `at ${savedAt}`
                                        : undefined
                            }
                        />
                    }
                >
                    <Button type="submit" size="lg" disabled={saving || !dirty}>
                        Save changes
                    </Button>
                </ActionBar>
            </form>

            <p
                data-slot="settings-saved-at-once"
                className="mt-16 max-w-2xl border-t border-border pt-8 text-base"
            >
                <span className="font-semibold">
                    From here on, changes are saved at once.
                </span>{' '}
                Collections and subjects are kept the moment you change them.
                “Save changes” above is only for the look, the home page words,
                the contact email and the shop.
            </p>

            <div className="mt-10">
                <CollectionsSection
                    collections={collections}
                    removed={removedCollections}
                    nameLimit={limits.collectionName}
                />
            </div>

            <div className="mt-12">
                <SubjectsSection
                    subjects={subjects}
                    removed={removedSubjects}
                    nameLimit={limits.subjectName}
                />
            </div>

            <DecisionDialog
                open={leaving !== null}
                title="Your changes aren’t saved yet."
                description="If you leave now, they will be lost. Your site stays as it is."
                choices={[
                    {
                        label: 'Leave without saving',
                        onChoose: () => leaving?.leave(),
                        tone: 'destructive',
                    },
                    {
                        label: 'Stay on this page',
                        onChoose: () => leaving?.stay(),
                        tone: 'primary',
                        recommended: true,
                    },
                ]}
            />
        </>
    );
}
