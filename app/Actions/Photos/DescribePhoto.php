<?php

namespace App\Actions\Photos;

use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use Illuminate\Database\Eloquent\Model;

/**
 * Sets a photograph's words: its label (her own working word, free text:
 * Front, Reverse, Detail…, seen only in the studio), its alt text, and its
 * caption (what visitors are shown beside it; D-241). Empty means none.
 * Lengths are checked by the caller.
 *
 * The caption is left as it is unless one is given: pass `false` (the
 * default) to keep it, null or '' to clear it.
 */
final class DescribePhoto
{
    /**
     * @return Model&HasPhotographs
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, Photograph $photo, ?string $label, ?string $altText, string|false|null $caption = false): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->apply($locked, $photo, $label, $altText, $caption))[1];
    }

    public function apply(Model&HasPhotographs $owner, Photograph $photo, ?string $label, ?string $altText, string|false|null $caption = false): void
    {
        $fresh = Photograph::withTrashed()->of($owner)->whereKey($photo->id)->lockForUpdate()->firstOrFail();
        $tidy = fn (?string $text): ?string => ($text = trim((string) preg_replace('/\s+/u', ' ', (string) $text))) === '' ? null : $text;

        $fresh->forceFill([
            'label' => $tidy($label),
            'alt_text' => $tidy($altText),
            ...($caption === false ? [] : ['caption' => $tidy($caption)]),
        ])->save();
    }
}
