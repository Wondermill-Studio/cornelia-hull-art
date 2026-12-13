// oxlint-disable-next-line no-restricted-imports -- `Forgetful` below is the mistake itself.
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { MoreLink } from '@/components/site/site-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { publicPage } from '@/layouts/public-layout';
import { useIsLeavingPage, useOwnPage } from '@/motion';
import type { PublicPageProps } from '@/types';

type Sample = {
    case: 'forgetful' | 'own' | 'steps';
    label: string;
    step: number | null;
    nextHref: string | null;
};

type SampleProps = PublicPageProps & { sample: Sample };

/**
 * Sample pages for the browser tests of page transitions (docs/motion.md;
 * App\Http\Controllers\StyleguideController::pageMotion). Not in
 * production. Each does something no real page does yet:
 *
 * - `forgetful` reads the current page where it should read its own, and
 *   fails as soon as another page has taken its place;
 * - `own` reads its own page, and writes what it read and whether it is
 *   being left where a test can see it;
 * - `steps` has one address per step, and names a `group` so that the
 *   steps are one page to the transition.
 */
export default function StyleguidePageMotion({ sample }: SampleProps) {
    return (
        <section
            aria-labelledby="sample-title"
            className="mx-auto flex w-full max-w-3xl flex-col gap-5 px-5 pt-20 pb-24 sm:px-10"
        >
            <h1 id="sample-title" className="text-h1 text-balance">
                {sample.label}
            </h1>
            <p className="text-body text-muted-foreground">
                Page motion sample · not in production
            </p>
            {sample.case === 'forgetful' && <Forgetful />}
            {sample.case === 'own' && <Own />}
            {sample.case === 'steps' && <Steps nextHref={sample.nextHref} />}
            <MoreLink href="/gallery">Go to the gallery</MoreLink>
        </section>
    );
}

/**
 * The mistake the layer has to survive: `usePage()` in a page describes
 * the page of the address, which is another page while this one leaves.
 * That page has no `sample`, and this throws.
 */
function Forgetful() {
    const { sample } = usePage<{ sample: Sample }>().props;

    return <p data-sample-read={sample.label}>Read: {sample.label}</p>;
}

/** What every part of a public page should do: read its own page. */
function Own() {
    const { url, props } = useOwnPage<{ sample?: Sample }>();
    const leaving = useIsLeavingPage();

    return (
        <p
            data-sample-own={props.sample?.label ?? 'another page'}
            data-sample-own-url={url}
            data-sample-own-leaving={leaving ? 'yes' : 'no'}
        >
            Read: {props.sample?.label ?? 'another page'}
        </p>
    );
}

/** What she typed stays in the page while the address moves on a step. */
function Steps({ nextHref }: { nextHref: string | null }) {
    const [note, setNote] = useState('');

    return (
        <form
            className="flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();

                if (nextHref) {
                    router.visit(nextHref, { preserveState: true });
                }
            }}
        >
            <Label htmlFor="sample-note">A note kept from step to step</Label>
            <Input
                id="sample-note"
                value={note}
                onChange={(event) => setNote(event.target.value)}
            />
            {nextHref && (
                <Button type="submit" className="w-fit">
                    Next step
                </Button>
            )}
        </form>
    );
}

StyleguidePageMotion.layout = (props: SampleProps) =>
    publicPage({
        transition:
            props.sample.case === 'steps'
                ? { group: 'page-motion-steps' }
                : undefined,
    });
