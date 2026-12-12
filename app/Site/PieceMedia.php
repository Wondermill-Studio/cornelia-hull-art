<?php

namespace App\Site;

use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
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
 * sequence, whatever was loaded. Call them P.
 *
 * A piece may have an authored thumbnail T, cut from one of its
 * photographs K, which she may also have left out of the piece's ordinary
 * photographs ("hidden"). T is _active_ when its files were made and both
 * K and the photograph the files were cut from are in P (the rule
 * PhotoPublisher publishes it by).
 *
 * | Case                                   | Tile                | Artwork page and share image |
 * | -------------------------------------- | ------------------- | ---------------------------- |
 * | No thumbnail                           | P                   | P                            |
 * | Active, K not hidden                   | T, then P without K | P                            |
 * | Active, K hidden                       | T, then P without K | P without K                  |
 * | Active, K hidden, K the only photograph| T                   | K (hiding is ignored)        |
 * | Not made yet, K hidden                 | P without K         | P without K                  |
 * | Not made yet, K not hidden             | P                   | P                            |
 * | K removed, staged or not ready         | P                   | P                            |
 *
 * So a tile never shows K as well as T; hiding K never hides the piece (a
 * piece's only photograph is always shown on its page); and hiding takes
 * effect whether or not the thumbnail has been made. A series has no
 * thumbnail.
 */
final class PieceMedia
{
    /**
     * @param  list<Photograph>  $public  The piece's public photographs, in her order.
     * @param  ArtworkThumbnail|null  $authored  The thumbnail, when its source is one of them.
     */
    private function __construct(
        private readonly array $public,
        private readonly ?ArtworkThumbnail $authored,
        private readonly bool $active,
    ) {}

    public static function of(Artwork|Series $piece, ?PhotoPublisher $publisher = null): self
    {
        $publisher ??= app(PhotoPublisher::class);
        $public = [];
        $ids = [];

        foreach ($piece->photographs as $photo) {
            if (self::hasAddress($photo, $publisher)) {
                $public[] = $photo;
                $ids[$photo->id] = true;
            }
        }

        $thumbnail = $piece instanceof Artwork ? $piece->thumbnail : null;

        // A thumbnail whose source is not public is dormant: as if there were none.
        if ($thumbnail === null || ! isset($ids[$thumbnail->photograph_id])) {
            return new self($public, null, false);
        }

        if (! $thumbnail->relationLoaded('artwork')) {
            $thumbnail->setRelation('artwork', $piece);
        }

        return new self(
            $public,
            $thumbnail,
            isset($ids[(int) $thumbnail->renderedPhotographId()]) && $publisher->thumbnailShouldBePublic($thumbnail),
        );
    }

    /**
     * The artwork page's views and the zoom: every public photograph,
     * whole, in her order; without the thumbnail's source when she left it
     * out, unless that would leave none.
     *
     * @return list<Photograph>
     */
    public function viewer(): array
    {
        if ($this->authored === null || ! $this->authored->hides_source || count($this->public) < 2) {
            return $this->public;
        }

        return $this->withoutSource();
    }

    /**
     * The one photograph that stands for the piece where a single picture
     * is shown whole (the share image, a cart line, an order): the first
     * of the viewer's.
     */
    public function cover(): ?Photograph
    {
        return $this->viewer()[0] ?? null;
    }

    /**
     * The authored thumbnail, only when it is active: made, and public.
     * Lists show it instead of the cover (PublicPresenter::thumbnail()).
     */
    public function thumbnail(): ?ArtworkThumbnail
    {
        return $this->active ? $this->authored : null;
    }

    /**
     * The whole photographs of a gallery tile, in order. With an active
     * thumbnail they follow it (the thumbnail gives the tile its picture
     * and its shape) and never include its source; without one the first
     * of them gives the tile its picture and shape and the others are
     * cycled through inside it.
     *
     * @return list<Photograph>
     */
    public function tile(): array
    {
        return $this->active ? $this->withoutSource() : $this->viewer();
    }

    /**
     * @return list<Photograph>
     */
    private function withoutSource(): array
    {
        $source = $this->authored?->photograph_id;

        return array_values(array_filter($this->public, fn (Photograph $photo): bool => $photo->id !== $source));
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
