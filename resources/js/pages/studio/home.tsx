import { Head, Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { ArrowRight, CircleCheck, PenLine, Plus, Search } from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { index as artworkIndex } from '@/routes/studio/artwork';
import { about as editAbout } from '@/routes/studio/pages';
import type { ArtworkSummary, StudioPermissions } from '@/types';

type Props = {
    /** Null when the person may not work on artwork. */
    drafts: { count: number; recent: ArtworkSummary[] } | null;
};

type HomeAction = {
    label: string;
    description: string;
    icon: LucideIcon;
    permission: keyof StudioPermissions;
    /**
     * Where it leads. An action is shown only once its screen exists:
     * set `href` to switch it on.
     */
    href: string | null;
};

/** Home's three big actions (plan section 8). */
const actions: HomeAction[] = [
    {
        label: 'Add a piece',
        description: 'Photograph and describe a new piece.',
        icon: Plus,
        permission: 'manageArtwork',
        href: null, // Work package 7: the new-piece wizard's address.
    },
    {
        label: 'Edit my About page',
        description: 'Change the words about you and your work.',
        icon: PenLine,
        permission: 'managePages',
        href: editAbout().url,
    },
    {
        label: 'Find a piece',
        description: 'Look through all your pieces.',
        icon: Search,
        permission: 'manageArtwork',
        href: artworkIndex().url,
    },
];

function firstName(name: string): string {
    return name.trim().split(/\s+/)[0] ?? name;
}

export default function StudioHome({ drafts }: Props) {
    const { auth } = usePage().props;
    const available = actions.filter(
        (action) => action.href !== null && auth.permissions[action.permission],
    );

    return (
        <>
            <Head title="Home" />

            <PageHeader
                title={`Hello, ${firstName(auth.user.name)}`}
                description="Welcome to your studio. This is where you look after your pieces and your site."
            />

            <div className="grid gap-10 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:items-start">
                {drafts && <NeedsAttention drafts={drafts} />}

                {available.length > 0 && (
                    <section aria-labelledby="home-actions">
                        <h2
                            id="home-actions"
                            className="mb-4 text-2xl font-semibold"
                        >
                            What would you like to do?
                        </h2>
                        <ul className="grid gap-4">
                            {available.map((action) => (
                                <li key={action.label}>
                                    <BigAction action={action} />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

function NeedsAttention({ drafts }: { drafts: NonNullable<Props['drafts']> }) {
    return (
        <section aria-labelledby="home-attention">
            <h2 id="home-attention" className="mb-4 text-2xl font-semibold">
                Needs your attention
            </h2>

            {drafts.count === 0 ? (
                <EmptyState
                    level={3}
                    icon={CircleCheck}
                    title="Nothing is waiting"
                    description="You have no unfinished pieces."
                />
            ) : (
                <>
                    <p className="mb-4 text-lg">
                        {drafts.count === 1
                            ? 'One piece is still a draft.'
                            : `${drafts.count} pieces are still drafts.`}{' '}
                        Drafts are not on the site until you put them there.
                    </p>
                    <ItemList label="Drafts">
                        {drafts.recent.map((piece) => (
                            // Work package 7: give each row href={…edit address}.
                            <ItemListRow
                                key={piece.id}
                                title={piece.title}
                                placeholderTitle={!piece.hasTitle}
                                meta={
                                    piece.changedAgo && (
                                        <>
                                            Changed{' '}
                                            <time
                                                dateTime={
                                                    piece.changedAt ?? undefined
                                                }
                                            >
                                                {piece.changedAgo}
                                            </time>
                                        </>
                                    )
                                }
                            />
                        ))}
                    </ItemList>
                    {drafts.count > drafts.recent.length && (
                        <p className="mt-4 text-base text-muted-foreground">
                            These are the {drafts.recent.length} you changed
                            most recently.{' '}
                            <Link
                                href={artworkIndex()}
                                className="rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                            >
                                See all your pieces
                            </Link>
                        </p>
                    )}
                </>
            )}
        </section>
    );
}

function BigAction({ action }: { action: HomeAction }) {
    return (
        <Link
            href={action.href ?? ''}
            className="group flex min-h-24 items-center gap-4 rounded-xl border-2 border-border bg-card p-5 text-card-foreground outline-none hover:border-foreground hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring"
        >
            <span className="flex size-12 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground">
                <action.icon aria-hidden="true" className="size-6" />
            </span>
            <span className="min-w-0 flex-1">
                <span className="block text-xl font-semibold">
                    {action.label}
                </span>
                <span className="block text-base text-muted-foreground">
                    {action.description}
                </span>
            </span>
            <ArrowRight
                aria-hidden="true"
                className="size-6 shrink-0 text-muted-foreground group-hover:text-foreground"
            />
        </Link>
    );
}
