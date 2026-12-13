import { Head, Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    ArrowRight,
    CircleCheck,
    Mail,
    MailWarning,
    PenLine,
    Plus,
    Search,
} from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import {
    create as addPiece,
    edit as editPiece,
    index as artworkIndex,
} from '@/routes/studio/artwork';
import { index as messagesIndex } from '@/routes/studio/inquiries';
import { siteSettings } from '@/routes/studio';
import { about as editAbout } from '@/routes/studio/pages';
import type { ArtworkSummary, StudioPermissions } from '@/types';

type Props = {
    /** Null when the person may not work on artwork. */
    drafts: { count: number; recent: ArtworkSummary[] } | null;
    /** Null when the person may not read visitors' messages. */
    messages: { waiting: number } | null;
    /**
     * Null when the person may not change Site settings. `noContactEmail`:
     * the site takes orders or requests and has no contact email address.
     * `mailNotReady`: on the live site, the host's mail settings are not
     * fit to go live (`php artisan site:check-mail`).
     */
    settings: { noContactEmail: boolean; mailNotReady: boolean } | null;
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
        href: addPiece().url,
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

export default function StudioHome({ drafts, messages, settings }: Props) {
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
                {(drafts ||
                    messages ||
                    settings?.noContactEmail ||
                    settings?.mailNotReady) && (
                    <NeedsAttention
                        drafts={drafts}
                        messages={messages}
                        settings={settings}
                    />
                )}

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

function NeedsAttention({ drafts, messages, settings }: Props) {
    const noContactEmail = settings?.noContactEmail ?? false;
    const mailNotReady = settings?.mailNotReady ?? false;
    const waiting = messages?.waiting ?? 0;
    const unfinished = drafts?.count ?? 0;

    return (
        <section aria-labelledby="home-attention">
            <h2 id="home-attention" className="mb-4 text-2xl font-semibold">
                Needs your attention
            </h2>

            {waiting > 0 && (
                <p className="mb-6 text-lg" data-test="home-messages">
                    <Link
                        href={messagesIndex({ query: { show: 'waiting' } })}
                        className="flex min-h-16 items-center gap-4 rounded-xl border-2 border-border bg-card px-5 py-4 text-card-foreground outline-none hover:border-foreground hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <Mail aria-hidden="true" className="size-6 shrink-0" />
                        <span className="font-semibold">
                            {waiting === 1
                                ? '1 message from a visitor is waiting for an answer.'
                                : `${waiting} messages from visitors are waiting for an answer.`}
                        </span>
                    </Link>
                </p>
            )}

            {noContactEmail && (
                <p className="mb-6 text-lg" data-test="home-no-contact-email">
                    <Link
                        href={`${siteSettings().url}#contact-heading`}
                        className="flex min-h-16 items-center gap-4 rounded-xl border-2 border-border bg-card px-5 py-4 text-card-foreground outline-none hover:border-foreground hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring"
                    >
                        <MailWarning
                            aria-hidden="true"
                            className="size-6 shrink-0"
                        />
                        <span>
                            <span className="block font-semibold">
                                The site has no contact email address.
                            </span>
                            <span className="block text-base text-muted-foreground">
                                Nobody is emailed when an order is paid or a
                                request arrives, and a buyer’s reply to one of
                                the site’s emails may reach nobody. Enter one in
                                Site settings.
                            </span>
                        </span>
                    </Link>
                </p>
            )}

            {mailNotReady && (
                <div
                    className="mb-6 flex min-h-16 items-center gap-4 rounded-xl border-2 border-border bg-card px-5 py-4 text-lg text-card-foreground"
                    data-test="home-mail-not-ready"
                >
                    <MailWarning
                        aria-hidden="true"
                        className="size-6 shrink-0"
                    />
                    <p>
                        <span className="block font-semibold">
                            The site’s email is not set up for the live site.
                        </span>
                        <span className="block text-base text-muted-foreground">
                            Its emails may not be sent, or may come from an
                            address nobody reads. Please tell the person who
                            looks after the site: “site:check-mail” says what is
                            wrong.
                        </span>
                    </p>
                </div>
            )}

            {unfinished === 0 || !drafts ? (
                waiting === 0 &&
                !noContactEmail &&
                !mailNotReady && (
                    <EmptyState
                        level={3}
                        icon={CircleCheck}
                        title="Nothing is waiting"
                        description={
                            !drafts
                                ? 'No message from a visitor is waiting for an answer.'
                                : messages
                                  ? 'You have no unfinished pieces, and no message is waiting for an answer.'
                                  : 'You have no unfinished pieces.'
                        }
                    />
                )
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
                            <ItemListRow
                                key={piece.id}
                                href={editPiece.url(piece.id)}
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
