<?php

namespace App\Catalog;

use App\Models\Artwork;
use Illuminate\Database\Eloquent\Builder;

/**
 * The "purchasing" filter of a list of pieces, in the gallery and in the
 * studio alike: everything, pieces whose original is for sale, or pieces
 * with a print on offer.
 *
 * What "for sale" and "on offer" mean is not decided here: each case only
 * names the scope of Artwork that holds the rule (Artwork::scopeOriginalOnOffer(),
 * Artwork::scopeWithPrintsOnOffer()), the same rules the public pages show
 * their flags by (App\Site\PublicPresenter).
 *
 * An auction is to be another way of selling one day (D-178). It would be
 * one more case here, with its own scope; nothing is built for it.
 */
enum PurchaseFilter: string
{
    case All = 'all';
    case ForSale = 'for-sale';
    case HasPrints = 'prints';

    public function label(): string
    {
        return match ($this) {
            self::All => 'All',
            self::ForSale => 'For sale',
            self::HasPrints => 'Has prints',
        };
    }

    /**
     * The filter an address names; null for a name that is none of them.
     * "all" is never written in an address: it is the filter left out.
     */
    public static function fromQuery(mixed $value): ?self
    {
        if ($value === null || $value === '') {
            return self::All;
        }

        $filter = is_string($value) ? self::tryFrom($value) : null;

        return $filter === self::All ? null : $filter;
    }

    /** As an address writes it: nothing for "all". */
    public function query(): ?string
    {
        return $this === self::All ? null : $this->value;
    }

    /**
     * @param  Builder<Artwork>  $query
     * @return Builder<Artwork>
     */
    public function apply(Builder $query): Builder
    {
        return match ($this) {
            self::All => $query,
            self::ForSale => $query->originalOnOffer(),
            self::HasPrints => $query->withPrintsOnOffer(),
        };
    }
}
