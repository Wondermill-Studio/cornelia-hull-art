import { CircleAlert, CircleCheck, CircleDashed } from 'lucide-react';
import type { Ref } from 'react';
import { RichTextContent } from '@/components/rich-text/rich-text-content';
import { cn } from '@/lib/utils';
import { offeringSummary } from './offering';
import { Picture } from './photos-field';
import type { ArtworkOptions } from './types';
import type { ArtworkEditor, Missing } from './use-artwork-editor';

/**
 * "Before it can go on the site": what is still missing, each a link to the
 * field. Says plainly when nothing is.
 *
 * When "Put on the site" has been refused, this same box is the answer: it
 * takes the refusal's words (`refused`) and becomes the alert, and anything
 * the server named that the list did not have (`also`) joins the one list.
 * There is never a second list beside it.
 */
export function MissingList<
    M extends Pick<Missing, 'key' | 'text' | 'targetId'> = Missing,
>({
    missing,
    onGo,
    headingLevel = 3,
    refused = null,
    also = [],
    alertRef,
}: {
    missing: M[];
    onGo: (item: M) => void;
    headingLevel?: 2 | 3;
    /** What the refusal said, once "Put on the site" has been refused. */
    refused?: string | null;
    /** The server's own messages; those about a control already listed are left out. */
    also?: M[];
    /** Where the focus goes when the refusal arrives. */
    alertRef?: Ref<HTMLElement>;
}) {
    const Heading = headingLevel === 2 ? 'h2' : 'h3';
    const listed = new Set(missing.map((item) => item.targetId));
    const lines =
        refused === null
            ? missing
            : [
                  ...missing,
                  ...also.filter((item) => !listed.has(item.targetId)),
              ];
    const Mark = refused === null ? CircleDashed : CircleAlert;

    return (
        <section
            ref={alertRef}
            aria-labelledby="artwork-missing"
            data-slot="missing-list"
            data-refused={refused === null ? undefined : true}
            role={refused === null ? undefined : 'alert'}
            tabIndex={refused === null ? undefined : -1}
            className={cn(
                'rounded-xl border border-border bg-card p-5 text-card-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
                refused !== null && 'border-2 border-destructive',
            )}
        >
            <Heading id="artwork-missing" className="text-xl font-semibold">
                Before it can go on the site
            </Heading>
            {refused !== null && (
                <p
                    data-slot="missing-refusal"
                    className="mt-2 text-base font-medium text-destructive-foreground"
                >
                    {refused}
                </p>
            )}
            {lines.length === 0 ? (
                refused === null && (
                    <p className="mt-2 flex items-center gap-2 text-base">
                        <CircleCheck
                            aria-hidden="true"
                            className="size-5 shrink-0"
                        />
                        Nothing is missing. It is ready to go on the site.
                    </p>
                )
            ) : (
                <ul className="mt-3 grid gap-2">
                    {lines.map((item) => (
                        <li
                            key={item.key}
                            className="flex items-start gap-2 text-base"
                        >
                            <Mark
                                aria-hidden="true"
                                className={cn(
                                    'mt-0.5 size-5 shrink-0',
                                    refused === null
                                        ? 'text-muted-foreground'
                                        : 'text-destructive-foreground',
                                )}
                            />
                            <a
                                href={`#${item.targetId}`}
                                onClick={(event) => {
                                    event.preventDefault();
                                    onGo(item);
                                }}
                                className="rounded-sm font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                            >
                                {item.text}
                            </a>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/**
 * The piece as it will read: its saved photographs, words and details,
 * leaving out whatever is not filled in. Shows what is stored, so the
 * description is the server's cleaned text.
 */
export function PieceReview({
    editor,
    options,
}: {
    editor: ArtworkEditor;
    options: ArtworkOptions;
}) {
    const stored = editor.record.values;
    const category = options.categories.find(
        (item) => item.id === stored.category_id,
    );
    const subjects = options.subjects.filter((subject) =>
        stored.subjects.includes(subject.id),
    );
    const facts = [
        stored.medium,
        stored.support,
        stored.dimensions,
        stored.year,
    ]
        .map((text) => text.trim())
        .filter((text) => text !== '');
    const [cover, ...others] = stored.photos;

    return (
        <article
            data-slot="piece-review"
            className="grid gap-6 rounded-xl border border-border bg-card p-6 text-card-foreground sm:p-8"
        >
            {cover ? (
                <Picture
                    detail={editor.detailOf(cover.id)}
                    preview={editor.previews[cover.id] ?? null}
                    size="gallery"
                    alt={cover.alt_text}
                    className="h-80 w-full"
                />
            ) : (
                <p className="text-base text-muted-foreground italic">
                    No photos yet.
                </p>
            )}

            {others.length > 0 && (
                <ul aria-label="More photos" className="flex flex-wrap gap-3">
                    {others.map((item) => (
                        <li key={item.id}>
                            <Picture
                                detail={editor.detailOf(item.id)}
                                preview={editor.previews[item.id] ?? null}
                                alt={item.alt_text}
                                className="h-24 w-32"
                            />
                        </li>
                    ))}
                </ul>
            )}

            <div className="grid gap-2">
                <h3 className="text-3xl font-semibold text-balance">
                    {stored.title.trim() || (
                        <span className="text-muted-foreground italic">
                            No title yet
                        </span>
                    )}
                </h3>
                {stored.summary.trim() !== '' && (
                    <p className="text-lg">{stored.summary}</p>
                )}
                {facts.length > 0 && (
                    <p className="text-base text-muted-foreground">
                        {facts.join(' · ')}
                    </p>
                )}
            </div>

            <dl className="grid gap-3 text-base sm:grid-cols-[10rem_minmax(0,1fr)]">
                <dt className="font-semibold">Collection</dt>
                <dd>
                    {category?.name ??
                        (options.removedCategory &&
                        stored.category_id === options.removedCategory.id ? (
                            `${options.removedCategory.name} (a collection you removed in Site settings)`
                        ) : (
                            <span className="text-muted-foreground italic">
                                Not chosen yet
                            </span>
                        ))}
                </dd>
                {subjects.length > 0 && (
                    <>
                        <dt className="font-semibold">Subjects</dt>
                        <dd>
                            {subjects.map((subject) => subject.name).join(', ')}
                        </dd>
                    </>
                )}
                <dt className="font-semibold">For sale?</dt>
                <dd>{offeringSummary(stored)}</dd>
                {stored.prints.length > 0 && (
                    <>
                        <dt className="font-semibold">Prints</dt>
                        <dd>
                            <ul className="grid gap-1">
                                {stored.prints.map((row) => (
                                    <li key={`${row.id}-${row.label}`}>
                                        {row.label}, ${row.price}
                                        {row.stock !== '' &&
                                            ` (${row.stock} available)`}
                                    </li>
                                ))}
                            </ul>
                        </dd>
                    </>
                )}
            </dl>

            {stored.description.trim() !== '' && (
                <RichTextContent
                    html={stored.description}
                    data-slot="piece-review-description"
                />
            )}
        </article>
    );
}
