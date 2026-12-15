import { ExhibitionTile } from '@/components/exhibition/exhibition-tile';
import type { TileFirstPhoto } from '@/components/exhibition/tile-photos';
import { CommerceFlags } from '@/components/site/commerce-flags';
import type { MaskChoice } from '@/lib/thumbnail/mask';
import type { OriginalFlag, PrintFlag, TilePhoto } from '@/types';

type ArtworkCardProps = {
    /**
     * The card's picture: the piece's authored thumbnail, or its cover
     * photograph, whole. It gives the card its shape. With `photos` it is
     * the first of them.
     */
    image: TileFirstPhoto;
    /**
     * A mask of this list's own for the picture, or `false` for none.
     * Left out, the thumbnail's own mask is used, if it has one.
     */
    mask?: MaskChoice;
    /**
     * The piece's other photographs. Given any, the card shows a dot for
     * each photograph and a visitor can go through them inside the card
     * (exhibition/tile-photos.tsx): they cover the first picture's frame.
     */
    photos?: TilePhoto[];
    /**
     * `false` where the browser's own drag must not pick the card's
     * picture up and carry it off (the gallery's tiles): neither the
     * picture nor, by it, the card's link is then draggable. A card with
     * `photos` is always so, because its picture is dragged across.
     */
    draggableImage?: boolean;
    title: string;
    /** e.g. "Painted stone" or "Framed painting · 2 faces". */
    medium?: string;
    year?: string | number;
    /** The original: for sale (with its price), on hold or sold. */
    original?: OriginalFlag;
    /** Prints that can be bought now, with their lowest price. */
    print?: PrintFlag;
    /**
     * For a list that can put the words away (ExhibitionTile): `true`, the
     * picture alone with an "i" that opens them.
     */
    labelsHidden?: boolean;
    /** Makes the whole card a link. */
    href?: string;
    /**
     * `tile` (default): on a tile, for frosted panels. `plain`: image and
     * caption straight on the page.
     */
    surface?: 'tile' | 'plain';
    loading?: 'lazy' | 'eager';
    className?: string;
};

/**
 * An artwork in a list: an exhibition tile (ExhibitionTile) with what is
 * known of a piece. Its picture is her thumbnail of it, or its cover
 * photograph, whole; beside the title its medium and year; under it what
 * can be bought (CommerceFlags). Anything left out is simply not shown.
 *
 * The tile itself, and the photographs a visitor goes through inside it,
 * are the exhibition's (components/exhibition); what is said of a piece
 * is decided here.
 */
export function ArtworkCard({
    medium,
    year,
    original,
    print,
    ...tile
}: ArtworkCardProps) {
    const meta = [medium, year].filter(Boolean).join(' · ');

    return (
        <ExhibitionTile detail={meta} {...tile}>
            <CommerceFlags original={original} print={print} />
        </ExhibitionTile>
    );
}
