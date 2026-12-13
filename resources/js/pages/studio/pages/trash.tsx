import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, RotateCcw, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { index, restore } from '@/routes/studio/pages';
import type { TrashedPageSummary } from '@/types';

/**
 * Pages moved to the trash, most recent first. Restore puts a page back
 * exactly as it was, on the site if it was on the site. Nothing here is
 * ever deleted for good (D-064).
 */
export default function PagesTrash({ pages }: { pages: TrashedPageSummary[] }) {
    const [restoring, setRestoring] = useState<number | null>(null);

    const restorePage = ({ id, title }: TrashedPageSummary) =>
        router.post(
            restore.url(id),
            {},
            {
                preserveScroll: true,
                onStart: () => setRestoring(id),
                onFinish: () => setRestoring(null),
                onSuccess: () =>
                    toast.success(`“${title}” is back with your pages.`),
            },
        );

    return (
        <>
            <Head title="Trash: pages" />

            <Link
                href={index()}
                className="mb-6 inline-flex items-center gap-2 rounded-sm text-base font-medium text-muted-foreground underline-offset-4 outline-none hover:text-foreground hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <ArrowLeft aria-hidden="true" className="size-5" />
                All pages
            </Link>

            <PageHeader
                title="Trash"
                description="Pages you moved to the trash. They are not on the site. Restore puts a page back just as it was."
            />

            {pages.length === 0 ? (
                <EmptyState
                    icon={Trash2}
                    title="The trash is empty"
                    description="Pages you move to the trash wait here until you want them back."
                />
            ) : (
                <ItemList label="Pages in the trash">
                    {pages.map((page) => (
                        <ItemListRow
                            key={page.id}
                            title={page.title}
                            placeholderTitle={!page.hasTitle}
                            meta={
                                page.trashedAgo && (
                                    <>
                                        Moved to the trash{' '}
                                        <time
                                            dateTime={
                                                page.trashedAt ?? undefined
                                            }
                                        >
                                            {page.trashedAgo}
                                        </time>
                                        {page.status === 'published' &&
                                            '. Restoring it puts it back on the site.'}
                                    </>
                                )
                            }
                            aside={
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="text-base"
                                    disabled={restoring !== null}
                                    aria-label={`Restore ${page.title}`}
                                    onClick={() => restorePage(page)}
                                >
                                    <RotateCcw aria-hidden="true" />
                                    Restore
                                </Button>
                            }
                        />
                    ))}
                </ItemList>
            )}
        </>
    );
}
