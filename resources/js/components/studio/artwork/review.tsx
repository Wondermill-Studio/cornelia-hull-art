import { CircleCheck, CircleDashed } from 'lucide-react';
import { RichTextContent } from '@/components/rich-text/rich-text-content';
import { Picture } from './photos-field';
import type { ArtworkOptions } from './types';
import type { ArtworkEditor, Missing } from './use-artwork-editor';

/**
 * "Before it can go on the site": what is still missing, each a link to the
 * field. Says plainly when nothing is.
 */
export function MissingList<
    M extends Pick<Missing, 'key' | 'text' | 'targetId'> = Missing,
>({
    missing,
    onGo,
    headingLevel = 3,
}: {
    missing: M[];
    onGo: (item: M) => void;
    headingLevel?: 2 | 3;
}) {
    const Heading = headingLevel === 2 ? 'h2' : 'h3';

    return (
        <section
            aria-labelledby="artwork-missing"
            data-slot="missing-list"
            className="rounded-xl border border-border bg-card p-5 text-card-foreground"
        >
            <Heading id="artwork-missing" className="text-xl font-semibold">
                Before it can go on the site
            </Heading>
            {missing.length === 0 ? (
                <p className="mt-2 flex items-center gap-2 text-base">
                    <CircleCheck
                        aria-hidden="true"
                        className="size-5 shrink-0"
                    />
                    Nothing is missing. It is ready to go on the site.
                </p>
            ) : (
                <ul className="mt-3 grid gap-2">
                    {missing.map((item) => (
                        <li
                            key={item.key}
                            className="flex items-start gap-2 text-base"
                        >
                            <CircleDashed
                                aria-hidden="true"
                                className="mt-0.5 size-5 shrink-0 text-muted-foreground"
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
    const availability = options.availability.find(
        (choice) => choice.value === stored.availability,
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
                    {category?.name ?? (
                        <span className="text-muted-foreground italic">
                            Not chosen yet
                        </span>
                    )}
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
                <dd>
                    {stored.sales_method === 'display_only'
                        ? 'Shown only: no price and no way to buy it on your site'
                        : (availability?.label ?? stored.availability)}
                    {stored.sales_method !== 'display_only' &&
                        stored.price.trim() !== '' &&
                        `, $${stored.price}`}
                </dd>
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
