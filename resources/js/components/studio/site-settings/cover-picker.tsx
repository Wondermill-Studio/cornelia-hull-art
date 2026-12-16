import { usePage } from '@inertiajs/react';
import { Check, ChevronsUpDown, LoaderCircle } from 'lucide-react';
import type { KeyboardEvent } from 'react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { CoverPicture } from '@/components/studio/cover-picture';
import { studioHeaders } from '@/components/studio/photos/use-photo-uploads';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { covers } from '@/routes/studio/site-settings/collections';
import type { CoverPiece, ShownCollectionRow } from '@/types';

/** Words as they are looked for: no capitals, no accents. */
function plain(words: string): string {
    return words.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
}

type Props = {
    collection: ShownCollectionRow;
    busy: boolean;
    /** The piece chosen, or null to leave it to the collection's first. */
    onChoose: (piece: CoverPiece | null) => void;
};

/**
 * "Choose cover": a list of the collection's pieces that visitors can see,
 * each with its small picture, and a box to find one by its title. The
 * list is asked for when it is opened, once, and its pictures as they
 * come into view.
 *
 * The box keeps the focus and the arrow keys move through the list (the
 * combobox pattern); Enter chooses, Escape closes.
 */
export function CoverPicker({ collection, busy, onChoose }: Props) {
    const userId = usePage().props.auth.user.id;
    const id = useId();
    const [open, setOpen] = useState(false);
    const [pieces, setPieces] = useState<CoverPiece[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [search, setSearch] = useState('');
    const [at, setAt] = useState(0);
    const list = useRef<HTMLUListElement>(null);
    const chosen = collection.cover?.chosen ? collection.cover.id : null;

    useEffect(() => {
        if (!open) {
            return;
        }

        const asked = new AbortController();

        fetch(covers.url(collection.id), {
            headers: studioHeaders(userId),
            credentials: 'same-origin',
            redirect: 'manual',
            signal: asked.signal,
        })
            .then((response) =>
                response.ok
                    ? (response.json() as Promise<{ pieces: CoverPiece[] }>)
                    : Promise.reject(new Error('refused')),
            )
            .then((body) => {
                setPieces(body.pieces);
                // Begins at the one chosen now (the first line is "none").
                setAt(
                    Math.max(
                        0,
                        body.pieces.findIndex((piece) => piece.id === chosen) +
                            1,
                    ),
                );
            })
            .catch(() => {
                if (!asked.signal.aborted) {
                    setFailed(true);
                }
            });

        return () => asked.abort();
        // Asked once for each opening.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const wanted = plain(search);
    /** The lines shown: "none" first, unless she is looking for a title. */
    const lines = useMemo<(CoverPiece | null)[]>(
        () =>
            wanted === ''
                ? [null, ...(pieces ?? [])]
                : (pieces ?? []).filter((piece) =>
                      plain(piece.title).includes(wanted),
                  ),
        [pieces, wanted],
    );
    const current = Math.min(at, lines.length - 1);

    useEffect(() => {
        list.current
            ?.querySelector('[data-current]')
            ?.scrollIntoView({ block: 'nearest' });
    }, [current, lines]);

    const onOpenChange = (next: boolean) => {
        if (next && busy) {
            return;
        }

        setOpen(next);

        if (next) {
            setPieces(null);
            setFailed(false);
            setSearch('');
            setAt(0);
        }
    };

    const choose = (piece: CoverPiece | null) => {
        setOpen(false);

        if ((piece?.id ?? null) !== chosen || collection.asleep) {
            onChoose(piece);
        }
    };

    const onKeyDown = (event: KeyboardEvent) => {
        const last = lines.length - 1;
        const to: Record<string, number> = {
            ArrowDown: Math.min(current + 1, last),
            ArrowUp: Math.max(current - 1, 0),
            PageDown: Math.min(current + 6, last),
            PageUp: Math.max(current - 6, 0),
        };

        if (event.key in to) {
            event.preventDefault();
            setAt(to[event.key]);
        } else if (event.key === 'Enter') {
            event.preventDefault();

            if (pieces && current >= 0) {
                choose(lines[current]);
            }
        }
    };

    return (
        <Popover open={open} onOpenChange={onOpenChange}>
            <PopoverTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    // Not `disabled`, which would drop the focus.
                    aria-disabled={busy || undefined}
                    aria-label={`Choose cover of ${collection.name}`}
                >
                    Choose cover
                    <ChevronsUpDown aria-hidden="true" />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                data-slot="cover-picker"
                aria-label={`Cover of ${collection.name}`}
                className="flex max-h-[min(28rem,var(--radix-popover-content-available-height))] w-[min(26rem,calc(100vw-1.5rem))] flex-col gap-2 p-2"
            >
                <Input
                    role="combobox"
                    aria-expanded="true"
                    aria-controls={`${id}-list`}
                    aria-activedescendant={
                        pieces && current >= 0
                            ? `${id}-${lines[current]?.id ?? 'none'}`
                            : undefined
                    }
                    aria-autocomplete="list"
                    aria-label="Find a piece by its title"
                    placeholder="Find a piece by its title"
                    autoComplete="off"
                    value={search}
                    className="h-11 shrink-0 text-base"
                    onChange={(event) => {
                        setSearch(event.target.value);
                        setAt(0);
                    }}
                    onKeyDown={onKeyDown}
                />

                <p role="status" className="px-2 text-base empty:hidden">
                    {failed ? (
                        'The pieces could not be fetched. Close this and try again.'
                    ) : pieces === null ? (
                        <span className="flex items-center gap-2 py-2 text-muted-foreground">
                            <LoaderCircle
                                aria-hidden="true"
                                className="size-5 motion-safe:animate-spin"
                            />
                            Fetching the pieces…
                        </span>
                    ) : wanted !== '' && lines.length === 0 ? (
                        'No piece in this collection has that in its title.'
                    ) : null}
                </p>

                {pieces !== null && (
                    <ul
                        ref={list}
                        id={`${id}-list`}
                        role="listbox"
                        aria-label={`Pieces in ${collection.name}`}
                        className="min-h-0 overflow-y-auto overscroll-contain"
                    >
                        {lines.map((piece, index) => {
                            const isChosen = (piece?.id ?? null) === chosen;

                            return (
                                <li
                                    key={piece?.id ?? 'none'}
                                    id={`${id}-${piece?.id ?? 'none'}`}
                                    role="option"
                                    aria-selected={isChosen}
                                    data-current={
                                        index === current ? '' : undefined
                                    }
                                    className="flex min-h-14 cursor-pointer items-center gap-3 rounded-sm px-2 py-1 text-base data-current:bg-accent data-current:text-accent-foreground"
                                    // The box keeps the focus.
                                    onPointerDown={(event) =>
                                        event.preventDefault()
                                    }
                                    onPointerMove={() => setAt(index)}
                                    onClick={() => choose(piece)}
                                >
                                    {piece && <CoverPicture piece={piece} />}
                                    <span className="min-w-0 flex-1 break-words">
                                        {piece
                                            ? piece.title
                                            : 'No choice: use the first piece in the collection'}
                                    </span>
                                    {isChosen && (
                                        <Check
                                            aria-hidden="true"
                                            className="size-5 shrink-0"
                                        />
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </PopoverContent>
        </Popover>
    );
}
