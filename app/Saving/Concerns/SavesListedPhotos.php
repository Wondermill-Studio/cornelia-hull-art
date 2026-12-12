<?php

namespace App\Saving\Concerns;

use App\Enums\PhotoState;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * The photographs of a record whose editor lists them in order (a piece,
 * a made-to-order series): how the list she arranged is written, through
 * the photo actions under the save's lock, and the rule that one of them
 * is ready before the record goes on the site. One copy, for
 * App\Saving\ArtworkForm and App\Saving\SeriesForm (D-129).
 *
 * `photos` is the list in order, the first the cover: `{id, label,
 * caption, alt_text, replaces}` (the label is hers alone, the caption is
 * what visitors are shown; D-241); `removed_photos` the photographs she removed, by
 * number. A photograph listed that is removed is restored; one with
 * `replaces` takes that photograph's place (ReplacePhoto); staged ones
 * (added while the record was on the site) become part of it
 * (StagedPhotos::adopt). Nothing is removed because it is missing from
 * the list, only because `removed_photos` names it: a photograph that
 * arrived while a save was on its way is never lost.
 */
trait SavesListedPhotos
{
    /**
     * Publish level: at least one of the photographs listed is ready to be
     * shown (its sizes are made).
     *
     * @param  mixed  $value  The list of photographs.
     */
    private function hasAPreparedPhoto(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        $ids = array_values(array_filter(array_map(fn ($item) => is_array($item) && is_numeric($item['id'] ?? null) ? (int) $item['id'] : null, $value)));
        $ready = Photograph::withTrashed()->whereKey($ids)->get()->contains(fn (Photograph $photo) => $photo->hasSizes());

        if (! $ready) {
            $fail('Wait until at least one photo is ready (it says “Preparing…” until then).');
        }
    }

    /**
     * Brings the record's photographs to the list she arranged, through the
     * photo actions, under the save's lock.
     *
     * @param  list<mixed>|null  $items  Null when the list was not saved (refused in a draft).
     * @param  list<int>  $removed
     */
    private function applyPhotos(Model&HasPhotographs $record, ?array $items, array $removed): bool
    {
        $before = $this->photoRows($record);
        $items = array_map(fn ($item) => (array) $item, $items ?? []);
        $listed = array_map(fn (array $item) => (int) $item['id'], $items);
        $find = fn (int $id): ?Photograph => Photograph::withTrashed()->of($record)->whereKey($id)->first();

        // 1. Removed: a soft delete each, recoverable. One she listed again
        // (she restored it) stays.
        foreach ($removed as $id) {
            $photo = $find($id);

            if ($photo !== null && ! $photo->trashed() && ! in_array($id, $listed, true)) {
                $this->remove->apply($record, $photo);
            }
        }

        // 2. Restored: listed, but removed.
        foreach ($items as $item) {
            $photo = $find((int) $item['id']);

            if ($photo !== null && $photo->trashed()) {
                $this->restore->apply($record, $photo);
            }
        }

        // 3. Replacements: on a draft at once; on a piece on the site the
        // old one is marked, and the swap made by adopt() below.
        foreach ($items as $item) {
            $old = is_numeric($item['replaces'] ?? null) ? $find((int) $item['replaces']) : null;
            $new = $find((int) $item['id']);

            if ($old === null || $new === null || $old->id === $new->id || $old->trashed() || $new->trashed()) {
                continue;
            }

            if (in_array($old->id, $listed, true)) {
                continue;
            }

            $this->replace->request($record, $old, $new);
        }

        // 4. Staged photographs she kept become part of the piece, with any
        // replacement waiting for them.
        $staged = Photograph::query()->of($record)->whereKey($listed)->where('state', PhotoState::Staged)->pluck('id')->map(intval(...))->values()->all();

        if ($staged !== []) {
            $this->staged->adopt($record, array_values($staged));
        }

        // 5. Labels, captions and descriptions, as she typed them.
        foreach ($items as $item) {
            $photo = Photograph::query()->of($record)->whereKey((int) $item['id'])->first();

            if ($photo === null) {
                continue;
            }

            $label = self::tidy($item['label'] ?? null);
            $alt = self::tidy($item['alt_text'] ?? null);
            // The caption (D-241) is changed only when the page sent one:
            // a list without the field leaves every caption as it is.
            $caption = array_key_exists('caption', $item) ? self::tidy($item['caption']) : $photo->caption;

            if ($photo->label !== $label || $photo->alt_text !== $alt || $photo->caption !== $caption) {
                $this->describe->apply($record, $photo, $label, $alt, $caption);
            }
        }

        // 6. Her order; any photograph not in her list (one that arrived
        // meanwhile, or is waiting for her) keeps its place after them.
        $current = Photograph::query()->of($record)->inOrder()->pluck('id')->map(intval(...))->all();
        $order = [...array_values(array_intersect($listed, $current)), ...array_values(array_diff($current, $listed))];

        if ($order !== $current) {
            $this->reorder->apply($record, $order);
        }

        return $before !== $this->photoRows($record);
    }

    /**
     * What a save can change about the record's photographs, to tell whether
     * it changed anything.
     *
     * @return array<int, array<string, mixed>>
     */
    private function photoRows(Model&HasPhotographs $record): array
    {
        return Photograph::withTrashed()->of($record)->orderBy('id')->get()
            ->map(fn (Photograph $photo) => Arr::only($photo->getAttributes(), ['id', 'state', 'position', 'label', 'caption', 'alt_text', 'replaced_by_id', 'deleted_at']))
            ->values()->all();
    }

    private static function tidy(mixed $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', is_string($text) ? $text : ''));

        return $text === '' ? null : $text;
    }
}
