<?php

namespace App\Site;

use App\Models\Artwork;
use App\Models\Photograph;
use App\Models\Series;
use App\Photos\DerivativeStore;
use App\Photos\PhotoPublisher;

/**
 * Which photographs of a piece are shown, in what order, where: the one
 * place that answers it, for the artwork page, the share image, lists and
 * gallery tiles (docs/plans/thumbnail-authoring.md, sections 4 and 5).
 * PublicPresenter turns what this gives into views; nothing else chooses
 * among a piece's photographs.
 *
 * It starts from the piece's `photographs` as PublicCatalog loaded them
 * (the public ones, in her order) and keeps those PhotoPublisher gives at
 * least one address for, so a photograph it would refuse is in no
 * sequence, whatever was loaded.
 *
 * Today every sequence is those photographs in her order. An authored
 * thumbnail (work package 4) changes the answers here: a `thumbnail()`
 * beside `cover()`, and `tile()` and `viewer()` without its hidden source.
 * Callers already ask the question they mean, so they stay as they are.
 */
final class PieceMedia
{
    /**
     * @param  list<Photograph>  $public  The piece's public photographs, in her order.
     */
    private function __construct(private readonly array $public) {}

    public static function of(Artwork|Series $piece, ?PhotoPublisher $publisher = null): self
    {
        $publisher ??= app(PhotoPublisher::class);
        $public = [];

        foreach ($piece->photographs as $photo) {
            if (self::hasAddress($photo, $publisher)) {
                $public[] = $photo;
            }
        }

        return new self($public);
    }

    /**
     * The artwork page's views and the zoom: every public photograph,
     * whole, in her order.
     *
     * @return list<Photograph>
     */
    public function viewer(): array
    {
        return $this->public;
    }

    /**
     * The one photograph that stands for the piece where a single picture
     * is shown whole (a list without cycling, the share image, a cart
     * line): the first of the viewer's.
     */
    public function cover(): ?Photograph
    {
        return $this->public[0] ?? null;
    }

    /**
     * A gallery tile's sequence. The first gives the tile its picture and
     * its shape; the others can be cycled through inside that shape.
     *
     * @return list<Photograph>
     */
    public function tile(): array
    {
        $cover = $this->cover();

        if ($cover === null) {
            return [];
        }

        return [$cover, ...array_values(array_filter($this->public, fn (Photograph $photo): bool => $photo !== $cover))];
    }

    /**
     * Whether PhotoPublisher gives an address for any size of the
     * photograph that was really made (the rule of PublicPresenter::image()).
     */
    private static function hasAddress(Photograph $photo, PhotoPublisher $publisher): bool
    {
        if (! $publisher->shouldBePublic($photo)) {
            return false;
        }

        /** @var array<string, mixed> $sizes */
        $sizes = is_array($photo->sizes) ? $photo->sizes : [];

        foreach ($sizes as $name => $size) {
            $width = is_array($size) && is_int($size['width'] ?? null) ? $size['width'] : 0;
            $height = is_array($size) && is_int($size['height'] ?? null) ? $size['height'] : 0;

            if ($width > 0 && $height > 0 && in_array((string) $name, DerivativeStore::names(), true)) {
                return true;
            }
        }

        return false;
    }
}
