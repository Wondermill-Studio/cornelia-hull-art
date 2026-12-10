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
import type { CollectionRow, SubjectRow, ThemeChoice } from '@/types';

type Settings = {
    theme: string;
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
    collections: CollectionRow[];
    removedCollections: CollectionRow[];
    subjects: SubjectRow[];
    removedSubjects: SubjectRow[];
};

/** Where each setting's message leads. */
const FIELD_IDS = {
    theme: 'site-theme',
    home_headline: 'site-home-headline',
    home_text: 'site-home-text',
    contact_email: 'site-contact-email',
} as const;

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
 * contact email and the shop, kept together with one Save, then the
 * gallery's collections and subjects, which change at once.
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
        values.homeHeadline !== settings.homeHeadline ||
        values.homeText !== settings.homeText ||
        values.contactEmail !== settings.contactEmail ||
        shopValues.enabled !== shop.enabled ||
        shopValues.shippingRate !== shop.shippingRate ||
        shopValues.shippingPage !== shop.shippingPage ||
        shopValues.returnsPage !== shop.returnsPage ||
        shopValues.privacyPage !== shop.privacyPage ||
        shopValues.commissions !== shop.commissions;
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
                home_headline: values.homeHeadline,
                home_text: values.homeText,
                contact_email: values.contactEmail,
                shop_enabled: shopValues.enabled,
                shipping_rate: shopValues.shippingRate,
                shipping_policy_page: shopValues.shippingPage,
                returns_policy_page: shopValues.returnsPage,
                privacy_policy_page: shopValues.privacyPage,
                commissions_enabled: shopValues.commissions,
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
                                    ? 'Your changes are still here. Press Save again.'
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
                        Save
                    </Button>
                </ActionBar>
            </form>

            <div className="mt-12">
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
                title="Your changes aren't saved yet."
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
