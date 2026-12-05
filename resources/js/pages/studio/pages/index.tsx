import { Head } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
    StatusLabel,
} from '@/components/studio';
import { edit } from '@/routes/studio/pages';
import type { PageSummary } from '@/types';

/**
 * The site's pages of words: About and Contact first, then any others. Each
 * row leads to the page's editor. Work package 9 adds new pages.
 */
export default function PagesIndex({ pages }: { pages: PageSummary[] }) {
    return (
        <>
            <Head title="Pages" />

            <PageHeader
                title="Pages"
                description="The pages of words on your site, such as About and Contact."
            />

            {pages.length === 0 ? (
                <EmptyState
                    icon={FileText}
                    title="No pages yet"
                    description="The site's pages will be listed here."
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
        </>
    );
}
