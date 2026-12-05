import { Head } from '@inertiajs/react';
import { Palette } from 'lucide-react';
import {
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
    StatusLabel,
} from '@/components/studio';
import type { ArtworkSummary } from '@/types';

/**
 * Every piece, in the site's order. Work package 7 adds search, the
 * "Add a piece" button (PageHeader's `action`), a link on each row to edit
 * it, and Trash.
 */
export default function ArtworkIndex({ pieces }: { pieces: ArtworkSummary[] }) {
    return (
        <>
            <Head title="Artwork" />

            <PageHeader
                title="Artwork"
                description="All your pieces, in the order the site shows them. Only pieces marked “On the site” can be seen by visitors."
            />

            {pieces.length === 0 ? (
                <EmptyState
                    icon={Palette}
                    title="No pieces yet"
                    description="When you add a piece, it will be listed here."
                />
            ) : (
                <>
                    <p className="mb-4 text-base text-muted-foreground">
                        {pieces.length === 1
                            ? '1 piece'
                            : `${pieces.length} pieces`}
                    </p>
                    <ItemList label="Pieces">
                        {pieces.map((piece) => (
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
                                aside={
                                    <StatusLabel
                                        status={piece.status}
                                        label={piece.statusLabel}
                                    />
                                }
                            />
                        ))}
                    </ItemList>
                </>
            )}
        </>
    );
}
