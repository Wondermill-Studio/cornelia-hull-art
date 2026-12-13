import { Head, Link, router } from '@inertiajs/react';
import { FileText, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
    StatusLabel,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { edit, store, trash } from '@/routes/studio/pages';
import type { PageSummary } from '@/types';

type Props = {
    pages: PageSummary[];
    /** How many pages are in the Trash. */
    trashCount: number;
};

/**
 * The site's pages of words: About and Contact first, then any others. Each
 * row leads to the page's editor. "Add a page" makes an untitled draft at
 * once and opens it; pages moved to the trash are in the Trash.
 */
export default function PagesIndex({ pages, trashCount }: Props) {
    const [adding, setAdding] = useState(false);

    const addPage = () =>
        router.post(
            store.url(),
            {},
            {
                onStart: () => setAdding(true),
                onFinish: () => setAdding(false),
            },
        );

    return (
        <>
            <Head title="Pages" />

            <PageHeader
                title="Pages"
                description="The pages of words on your site, such as About and Contact."
                action={
                    <Button
                        type="button"
                        size="lg"
                        className="text-base"
                        disabled={adding}
                        onClick={addPage}
                    >
                        <Plus aria-hidden="true" />
                        Add a page
                    </Button>
                }
            />

            {pages.length === 0 ? (
                <EmptyState
                    icon={FileText}
                    title="No pages yet"
                    description="The site’s pages will be listed here."
                />
            ) : (
                <ItemList label="Pages">
                    {pages.map((page) => (
                        <ItemListRow
                            key={page.id}
                            title={page.title}
                            placeholderTitle={!page.hasTitle}
                            href={edit.url(page.id)}
                            meta={
                                page.changedAgo && (
                                    <>
                                        Changed{' '}
                                        <time
                                            dateTime={
                                                page.changedAt ?? undefined
                                            }
                                        >
                                            {page.changedAgo}
                                        </time>
                                    </>
                                )
                            }
                            aside={
                                <StatusLabel
                                    status={page.status}
                                    label={page.statusLabel}
                                />
                            }
                        />
                    ))}
                </ItemList>
            )}

            <p className="mt-6">
                <Link
                    href={trash()}
                    className="inline-flex items-center gap-2 rounded-sm text-base font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                >
                    <Trash2 aria-hidden="true" className="size-5" />
                    {trashCount === 0
                        ? 'Trash (empty)'
                        : trashCount === 1
                          ? 'Trash (1 page)'
                          : `Trash (${trashCount} pages)`}
                </Link>
            </p>
        </>
    );
}
