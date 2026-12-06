<?php

namespace App\Actions\Photos;

use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use Illuminate\Database\Eloquent\Model;

/**
 * Sets a photograph's label (free text: Front, Reverse, Detail…) and its
 * alt text. Empty means none. Lengths are checked by the caller.
 */
final class DescribePhoto
{
    /**
     * @return Model&HasPhotographs
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, Photograph $photo, ?string $label, ?string $altText): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->apply($locked, $photo, $label, $altText))[1];
    }

    public function apply(Model&HasPhotographs $owner, Photograph $photo, ?string $label, ?string $altText): void
    {
        $fresh = Photograph::withTrashed()->of($owner)->whereKey($photo->id)->lockForUpdate()->firstOrFail();
        $tidy = fn (?string $text): ?string => ($text = trim((string) preg_replace('/\s+/u', ' ', (string) $text))) === '' ? null : $text;

        $fresh->forceFill(['label' => $tidy($label), 'alt_text' => $tidy($altText)])->save();
    }
}
