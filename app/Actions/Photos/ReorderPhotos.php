<?php

namespace App\Actions\Photos;

use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use Illuminate\Database\Eloquent\Model;

/**
 * Puts a piece's photographs in a new order. The list must name every
 * photograph of the piece that is not removed, once; the first is the cover.
 */
final class ReorderPhotos
{
    /**
     * @param  list<int>  $order
     * @return Model&HasPhotographs
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, array $order): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->apply($locked, $order))[1];
    }

    /**
     * @param  list<int>  $order
     */
    public function apply(Model&HasPhotographs $owner, array $order): void
    {
        $current = Photograph::query()->of($owner)->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $sent = array_map(intval(...), $order);
        $sorted = $sent;
        sort($sorted);

        if ($sorted !== $current) {
            throw new PhotoActionRefused('not_in_order');
        }

        foreach ($sent as $position => $id) {
            Photograph::query()->whereKey($id)->update(['position' => $position]);
        }
    }
}
