<?php

namespace App\Saving;

use App\Actions\Photos\DescribePhoto;
use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\ReorderPhotos;
use App\Actions\Photos\ReplacePhoto;
use App\Actions\Photos\RestorePhoto;
use App\Actions\Photos\StagedPhotos;
use App\Enums\ActivityAction;
use App\Enums\ListingStatus;
use App\Enums\PhotoState;
use App\Enums\SeriesOrderMode;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Photos\PhotoPresenter;
use App\Photos\PhotoPublisher;
use App\Rules\DistinctInColumn;
use App\Rules\RichTextMaxLength;
use App\Saving\Concerns\SavesListedPhotos;
use App\Support\ActivityRecorder;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A made-to-order series in the studio's editor (Phase 5, work package 6;
 * plan section 11): one definition of its fields, both levels of
 * validation and how its whole intended state is written, for
 * App\Saving\RecordSaver. The same save contract and the same photograph
 * parts as a piece (App\Saving\ArtworkForm, D-129).
 *
 * The fields, as `values` carries them:
 *
 * | Field          | Shape                                                                                     |
 * | -------------- | ----------------------------------------------------------------------------------------- |
 * | title, summary, lead_time, note_prompt | text; empty is none                                               |
 * | description    | rich text (HTML), cleaned by the model's cast; no pictures                                |
 * | order_mode     | direct (bought at its price) or approved_first (asked for; Cornelia agrees each one)      |
 * | price          | what she typed, in dollars; empty is none. Stored in whole cents                          |
 * | accepts_notes  | true or false: whether a buyer may write a note                                           |
 * | photos         | its photographs in order, the first the cover: `{id, label, caption, alt_text, replaces}`          |
 * | removed_photos | photographs she removed, by number                                                        |
 * | styles         | its styles in order: `{id (null for a new one), label, price (what it adds: "", "10",     |
 * |                | "-5"), photos (the numbers of the photographs that show it)}`                             |
 *
 * **Styles and their photographs (D-173).** Which photographs show a
 * style travels with the style, so a style and its photographs are saved
 * or refused together. Every number must be a photograph of this very
 * series: another series', a piece's or a page's is refused. One
 * photograph may show several styles; nothing is stored twice. Within a
 * style the photographs keep the order of the series' own list, so the
 * style's first is the first of hers that shows it.
 *
 * **Removing a style** deletes it. An order that names it keeps its own
 * copy of the style's name and price, and only its link to the row is
 * cleared (the database does that); nothing about the order changes.
 *
 * A series on the site is saved at publish level, all or nothing, and
 * only when she presses Save changes; a draft or a hidden series saves
 * itself, each valid field on its own.
 *
 * To be on the site a series needs: a title; at least one photograph, one
 * of them ready; a description of every photograph for people who cannot
 * see it; and, when it is bought directly, a price above 0 that stays
 * above 0 in every style. A series made by request needs no price.
 *
 * @extends RecordForm<Series>
 */
final class SeriesForm extends RecordForm
{
    use SavesListedPhotos;

    public const TITLE_MAX = 160;

    public const SUMMARY_MAX = 300;

    public const LEAD_TIME_MAX = 160;

    public const NOTE_PROMPT_MAX = 160;

    /** Characters a reader sees in the description (markup does not count). */
    public const DESCRIPTION_MAX = 5_000;

    public const DESCRIPTION_MARKUP_MAX = 10 * self::DESCRIPTION_MAX;

    public const PHOTOS_MAX = 60;

    public const STYLES_MAX = 30;

    public const STYLE_LABEL_MAX = 60;

    private const NOT_A_PRICE = 'The price must be a number, such as 85.';

    private const NOT_AN_ADJUSTMENT = 'What a style adds must be a number, such as 10, or -5 to take off. Leave it empty for the same price.';

    private const SAME_STYLE = 'Two styles have the same name. Give each a different one.';

    private const UNREADABLE_STYLES = 'The styles could not be read. Reload the page.';

    private const NOT_ITS_PHOTO = 'A style can only show photos of this series. Reload the page.';

    public function __construct(
        private readonly DescribePhoto $describe,
        private readonly RemovePhoto $remove,
        private readonly RestorePhoto $restore,
        private readonly ReplacePhoto $replace,
        private readonly ReorderPhotos $reorder,
        private readonly StagedPhotos $staged,
    ) {}

    public function fields(): array
    {
        return [
            'photos', 'removed_photos',
            'title', 'summary', 'description',
            'styles',
            'order_mode', 'price', 'lead_time', 'accepts_notes', 'note_prompt',
        ];
    }

    public function rules(Model $record, ValidationLevel $level): array
    {
        $publish = $level === ValidationLevel::Publish;
        // Its own photographs, removed ones too (listing one restores it).
        $photoIds = Photograph::withTrashed()->where('series_id', $record->id)->pluck('id')->map(intval(...))->all();
        $styleIds = SeriesStyle::query()->where('series_id', $record->id)->pluck('id')->map(intval(...))->all();
        $belongs = fn (array $ids, string $message): Closure => function (string $attribute, mixed $value, Closure $fail) use ($ids, $message): void {
            if (! in_array((int) $value, $ids, true)) {
                $fail($message);
            }
        };
        $photo = $belongs($photoIds, 'This photo is not one of this series’ photos. Reload the page.');
        $direct = fn (Fluent $input): bool => $input->get('order_mode') === SeriesOrderMode::Direct->value;

        return [
            'title' => [$publish ? 'required' : 'nullable', 'string', 'max:'.self::TITLE_MAX],
            'summary' => ['nullable', 'string', 'max:'.self::SUMMARY_MAX],
            'description' => [
                'bail',
                'nullable',
                'string',
                'max:'.self::DESCRIPTION_MARKUP_MAX,
                new RichTextMaxLength(self::DESCRIPTION_MAX, 'Keep the description to :max characters or fewer.'),
            ],
            'order_mode' => ['required', 'string', Rule::in(array_map(fn (SeriesOrderMode $mode) => $mode->value, SeriesOrderMode::cases()))],
            'price' => [
                'nullable',
                // Only a series that is bought directly needs a price.
                ...($publish ? [Rule::when($direct, ['required', $this->isNotFree(...)])] : []),
                'string',
                'max:20',
                $this->isPrice(...),
            ],
            'lead_time' => ['nullable', 'string', 'max:'.self::LEAD_TIME_MAX],
            'accepts_notes' => ['boolean'],
            'note_prompt' => ['nullable', 'string', 'max:'.self::NOTE_PROMPT_MAX],

            'photos' => ['array', 'max:'.self::PHOTOS_MAX, ...($publish ? ['min:1', $this->hasAPreparedPhoto(...)] : [])],
            'photos.*' => ['array'],
            'photos.*.id' => ['required', 'integer', 'distinct', $photo],
            'photos.*.label' => ['nullable', 'string', 'max:'.(int) config('photos.label_max', 100)],
            'photos.*.caption' => ['nullable', 'string', 'max:'.(int) config('photos.caption_max', 200)],
            'photos.*.alt_text' => [$publish ? 'required' : 'nullable', 'string', 'max:'.(int) config('photos.alt_text_max', 1000)],
            'photos.*.replaces' => ['nullable', 'integer', $photo],
            'removed_photos' => ['array', 'max:200'],
            'removed_photos.*' => ['integer', 'distinct', $photo],

            'styles' => ['array', 'max:'.self::STYLES_MAX],
            'styles.*' => ['array'],
            'styles.*.id' => ['nullable', 'integer', 'distinct', $belongs($styleIds, 'This style is no longer in this series. Reload the page.')],
            'styles.*.label' => [
                'required',
                'string',
                'max:'.self::STYLE_LABEL_MAX,
                'distinct:ignore_case',
                // As the unique index compares them.
                new DistinctInColumn('styles', 'label', 'series_styles', 'label', self::SAME_STYLE),
            ],
            'styles.*.price' => ['nullable', 'string', 'max:20', $this->isAdjustment(...), ...($publish ? [Rule::when($direct, [$this->leavesAPrice()])] : [])],
            // Each photograph once within a style. (Not Laravel's
            // `distinct`, which would compare across the styles and so
            // refuse a photograph that shows two of them.)
            'styles.*.photos' => ['array', 'max:'.self::PHOTOS_MAX, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value) && count($value) !== count(array_unique(array_map(fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $value)))) {
                    $fail(self::UNREADABLE_STYLES);
                }
            }],
            // The server's own rule, whatever the editor sends: a style
            // shows only photographs of its own series.
            'styles.*.photos.*' => ['integer', $belongs($photoIds, self::NOT_ITS_PHOTO)],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Give the series a title.',
            'title.string' => 'The title must be words.',
            'title.max' => 'Keep the title to :max characters or fewer.',
            'summary.string' => 'The short description must be words.',
            'summary.max' => 'Keep the short description to :max characters or fewer.',
            'description.string' => 'The description must be words.',
            'description.max' => 'The description is too long to save. Keep it to '.number_format(self::DESCRIPTION_MAX).' characters or fewer.',
            'order_mode.required' => 'Choose how a piece from this series is bought.',
            'order_mode.string' => 'Choose how a piece from this series is bought.',
            'order_mode.in' => 'Choose how a piece from this series is bought.',
            'price.required' => 'Give a price, because a piece from this series is bought directly.',
            'price.string' => self::NOT_A_PRICE,
            'price.max' => self::NOT_A_PRICE,
            'lead_time.string' => 'How long it takes must be words.',
            'lead_time.max' => 'Keep how long it takes to :max characters or fewer.',
            'accepts_notes.boolean' => 'Choose yes or no.',
            'note_prompt.string' => 'The words above the note must be words.',
            'note_prompt.max' => 'Keep the words above the note to :max characters or fewer.',
            'photos.array' => 'The photos could not be read. Reload the page.',
            'photos.min' => 'Add at least one photo of the series.',
            'photos.max' => 'A series can have up to :max photos.',
            'photos.*.array' => 'The photos could not be read. Reload the page.',
            'photos.*.id.required' => 'The photos could not be read. Reload the page.',
            'photos.*.id.integer' => 'The photos could not be read. Reload the page.',
            'photos.*.id.distinct' => 'This photo is in the list twice. Reload the page.',
            'photos.*.label.string' => 'The label must be words.',
            'photos.*.label.max' => 'Keep the label to :max characters or fewer.',
            'photos.*.caption.string' => 'The caption must be words.',
            'photos.*.caption.max' => 'Keep the caption to :max characters or fewer.',
            'photos.*.alt_text.required' => 'Describe what this photo shows, for people who cannot see it.',
            'photos.*.alt_text.string' => 'The description of the photo must be words.',
            'photos.*.alt_text.max' => 'Keep the description of the photo to :max characters or fewer.',
            'photos.*.replaces.integer' => 'The photos could not be read. Reload the page.',
            'removed_photos.array' => 'The removed photos could not be read. Reload the page.',
            'removed_photos.max' => 'The removed photos could not be read. Reload the page.',
            'removed_photos.*.integer' => 'The removed photos could not be read. Reload the page.',
            'removed_photos.*.distinct' => 'The removed photos could not be read. Reload the page.',
            'styles.array' => self::UNREADABLE_STYLES,
            'styles.max' => 'A series can have up to :max styles.',
            'styles.*.array' => self::UNREADABLE_STYLES,
            'styles.*.id.integer' => self::UNREADABLE_STYLES,
            'styles.*.id.distinct' => self::UNREADABLE_STYLES,
            'styles.*.label.required' => 'Give this style a name, such as “Pig” or “Sheep”.',
            'styles.*.label.string' => 'The style’s name must be words.',
            'styles.*.label.max' => 'Keep the style’s name to :max characters or fewer.',
            'styles.*.label.distinct' => self::SAME_STYLE,
            'styles.*.price.string' => self::NOT_AN_ADJUSTMENT,
            'styles.*.price.max' => self::NOT_AN_ADJUSTMENT,
            'styles.*.photos.array' => self::UNREADABLE_STYLES,
            'styles.*.photos.max' => self::UNREADABLE_STYLES,
            'styles.*.photos.*.integer' => self::NOT_ITS_PHOTO,
        ];
    }

    public function levelFor(Model $record): ValidationLevel
    {
        return $record->status === ListingStatus::Published ? ValidationLevel::Publish : ValidationLevel::Draft;
    }

    public function apply(Model $record, array $values): bool
    {
        foreach (['title', 'summary', 'lead_time', 'note_prompt'] as $field) {
            if (array_key_exists($field, $values)) {
                $text = self::textOrNull($values[$field]);
                // A draft may be saved before it has a title; the column is not null.
                $record->setAttribute($field, $field === 'title' ? (string) $text : ($text !== null ? trim($text) : null));
            }
        }

        if (array_key_exists('description', $values)) {
            // Cleaned by the model's cast as it is set.
            $record->description = self::textOrNull($values['description']);
        }

        if (array_key_exists('order_mode', $values) && is_string($values['order_mode'])) {
            $record->order_mode = SeriesOrderMode::from($values['order_mode']);
        }

        if (array_key_exists('price', $values)) {
            $record->base_price_cents = ArtworkForm::cents($values['price']);
        }

        if (array_key_exists('accepts_notes', $values)) {
            $record->accepts_notes = (bool) $values['accepts_notes'];
        }

        $related = false;

        if (array_key_exists('photos', $values) || array_key_exists('removed_photos', $values)) {
            $related = $this->applyPhotos(
                $record,
                array_key_exists('photos', $values) ? array_values((array) $values['photos']) : null,
                array_values(array_map(intval(...), (array) ($values['removed_photos'] ?? []))),
            );
        }

        if (array_key_exists('styles', $values)) {
            $related = $this->applyStyles($record, array_values((array) $values['styles'])) || $related;
        }

        // The order within each style follows the series' own list, which
        // either field may have changed.
        $related = $this->orderStylePhotos($record) || $related;

        // A saved change to a series on the site is worth a line in the
        // log; a draft's autosaves are not.
        if ($record->isOnSite() && ($related || $record->isDirty())) {
            ActivityRecorder::record(ActivityAction::Changed, $record, $record->photoOwnerLabel());
        }

        return $related;
    }

    public function values(Model $record): array
    {
        return [
            'photos' => Photograph::query()->of($record)->where('state', PhotoState::Live)->inOrder()->get()
                ->map(fn (Photograph $photo) => [
                    'id' => $photo->id,
                    'label' => $photo->label ?? '',
                    'caption' => $photo->caption ?? '',
                    'alt_text' => $photo->alt_text ?? '',
                    'replaces' => null,
                ])->values()->all(),
            'removed_photos' => [],
            'title' => $record->title,
            'summary' => $record->summary ?? '',
            'description' => $record->description ?? '',
            'styles' => $record->styles()->where('is_active', true)->get()
                ->map(fn (SeriesStyle $style) => [
                    'id' => $style->id,
                    'label' => $style->label,
                    'price' => self::adjustment($style->price_adjustment_cents),
                    // Every photograph it is said to show, removed ones
                    // too: restoring one brings its ticks back with it.
                    'photos' => DB::table('photograph_series_style')->where('series_style_id', $style->id)
                        ->orderBy('position')->orderBy('photograph_id')->pluck('photograph_id')->map(intval(...))->all(),
                ])->values()->all(),
            'order_mode' => $record->order_mode->value,
            'price' => ArtworkForm::dollars($record->base_price_cents),
            'lead_time' => $record->lead_time ?? '',
            'accepts_notes' => $record->accepts_notes,
            'note_prompt' => $record->note_prompt ?? '',
        ];
    }

    public function meta(Model $record): array
    {
        $photos = PhotoPresenter::all($record);

        return [
            'status' => $record->status->value,
            'status_label' => $record->status->label(),
            // Made on first publication; never changes afterwards.
            'slug' => $record->slug,
            'published_at' => $record->published_at?->toIso8601String(),
            'photo_details' => ['photos' => $photos['photos'], 'removed' => $photos['removed']],
        ];
    }

    public function afterCommit(Model $record): void
    {
        app(PhotoPublisher::class)->syncOwner($record);
    }

    /** "" for nothing added; "10", "-5", "2.50". */
    public static function adjustment(int $cents): string
    {
        return $cents === 0 ? '' : ($cents < 0 ? '-' : '').ArtworkForm::dollars(abs($cents));
    }

    /**
     * Whole cents from what she typed for a style ("", "10", "+10", "-5",
     * "2.50"); null when it is not a number of dollars.
     */
    public static function adjustmentCents(mixed $value): ?int
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        if ($text === '') {
            return 0;
        }

        // A typed minus sign, or the longer one a phone's keyboard gives.
        $negative = preg_match('/^[-\x{2212}\x{2013}]/u', $text) === 1;
        $cents = ArtworkForm::cents((string) preg_replace('/^[-+\x{2212}\x{2013}]\s*/u', '', $text));

        return $cents === null ? null : ($negative ? -$cents : $cents);
    }

    private function isPrice(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $cents = ArtworkForm::cents($value);

        if ($cents === null) {
            $fail(is_string($value) && preg_match('/^\s*\$?\s*\d+,\d{1,2}\s*$/', $value) === 1 ? 'Use a point before the cents, such as 12.50.' : self::NOT_A_PRICE);
        } elseif ($cents > ArtworkForm::PRICE_MAX_DOLLARS * 100) {
            $fail('The price must be '.number_format(ArtworkForm::PRICE_MAX_DOLLARS).' or less.');
        }
    }

    private function isNotFree(string $attribute, mixed $value, Closure $fail): void
    {
        if (ArtworkForm::cents($value) === 0) {
            $fail('Give a price above 0, because a piece from this series is bought directly.');
        }
    }

    private function isAdjustment(string $attribute, mixed $value, Closure $fail): void
    {
        $cents = self::adjustmentCents($value);

        if ($cents === null || abs($cents) > ArtworkForm::PRICE_MAX_DOLLARS * 100) {
            $fail(self::NOT_AN_ADJUSTMENT);
        }
    }

    /**
     * Publish level, for a series bought directly: no style takes the
     * price to nothing or below. Read from the save's own values, so the
     * price and the styles are judged together.
     */
    private function leavesAPrice(): ValidationRule
    {
        return new class implements DataAwareRule, ValidationRule
        {
            /** @var array<string, mixed> */
            private array $data = [];

            /**
             * @param  array<string, mixed>  $data
             */
            public function setData(array $data): static
            {
                $this->data = $data;

                return $this;
            }

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                $base = ArtworkForm::cents($this->data['price'] ?? null);
                $adds = SeriesForm::adjustmentCents($value);

                // No price, or one that cannot be read, is said at the price.
                if ($base === null || $base === 0 || $adds === null) {
                    return;
                }

                if ($base + $adds < 1) {
                    $fail('This would bring the price of this style to 0 or less. Take off less than the series’ price.');
                }
            }
        };
    }

    /**
     * Brings the series' styles to the list: updates those it names, adds
     * new ones, deletes the rest, in the order given, and sets which
     * photographs show each.
     *
     * @param  list<mixed>  $rows
     */
    private function applyStyles(Series $record, array $rows): bool
    {
        $existing = SeriesStyle::query()->where('series_id', $record->id)->lockForUpdate()->get()->keyBy('id');
        $own = Photograph::withTrashed()->where('series_id', $record->id)->pluck('id')->map(intval(...))->all();
        $rows = array_map(fn ($row) => (array) $row, $rows);
        $named = array_filter(array_map(fn (array $row) => is_numeric($row['id'] ?? null) ? (int) $row['id'] : null, $rows));
        $keep = [];
        $pending = [];
        $changed = false;

        foreach ($rows as $position => $row) {
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : null;
            $label = trim((string) ($row['label'] ?? ''));
            $style = $id !== null ? $existing->get($id) : null;
            // A style the editor added has no number until it reloads, so
            // each save sends it without one: the stored style of the
            // same name is that style, not a second one.
            $style ??= $existing->first(fn (SeriesStyle $stored): bool => Str::lower($stored->label) === Str::lower($label)
                && ! in_array($stored->id, $named, true) && ! in_array($stored->id, $keep, true));
            $style ??= new SeriesStyle(['series_id' => $record->id]);

            $style->forceFill([
                'label' => $label,
                'price_adjustment_cents' => (int) self::adjustmentCents($row['price'] ?? null),
                'sort_order' => $position,
                'is_active' => true,
            ]);

            if ($style->exists) {
                $keep[] = $style->id;
            }

            $pending[] = [$style, array_values(array_intersect(array_unique(array_map(intval(...), (array) ($row['photos'] ?? []))), $own))];
        }

        // Removed: its list of photographs goes with it. An order that
        // names it keeps its own words; the database clears the link.
        $gone = $existing->keys()->diff($keep)->all();

        if ($gone !== []) {
            DB::table('photograph_series_style')->whereIn('series_style_id', $gone)->delete();
            SeriesStyle::query()->whereKey($gone)->delete();
            $changed = true;
        }

        // Names are unique per series: two styles that swap names would
        // collide half way, so changed names are moved aside first.
        foreach ($pending as [$style]) {
            if ($style->exists && $style->isDirty('label')) {
                SeriesStyle::query()->whereKey($style->id)->update(['label' => '~'.$style->id.'~'.Str::random(8)]);
            }
        }

        foreach ($pending as [$style, $photos]) {
            if (! $style->exists || $style->isDirty()) {
                $style->save();
                $changed = true;
            }

            $now = DB::table('photograph_series_style')->where('series_style_id', $style->id)->pluck('photograph_id')->map(intval(...))->all();
            $drop = array_values(array_diff($now, $photos));
            $add = array_values(array_diff($photos, $now));

            if ($drop !== []) {
                DB::table('photograph_series_style')->where('series_style_id', $style->id)->whereIn('photograph_id', $drop)->delete();
            }

            foreach ($add as $photoId) {
                DB::table('photograph_series_style')->insert(['series_style_id' => $style->id, 'photograph_id' => $photoId, 'position' => 0]);
            }

            $changed = $changed || $drop !== [] || $add !== [];
        }

        return $changed;
    }

    /**
     * Within each style its photographs take the order of the series' own
     * list (removed ones after the others), so a style's first photograph
     * is the first of hers that shows it.
     */
    private function orderStylePhotos(Series $record): bool
    {
        $order = array_flip(Photograph::withTrashed()->where('series_id', $record->id)
            ->orderByRaw('deleted_at is not null')->orderBy('position')->orderBy('id')->pluck('id')->map(intval(...))->all());
        $rows = DB::table('photograph_series_style')
            ->whereIn('series_style_id', SeriesStyle::query()->where('series_id', $record->id)->select('id'))
            ->get(['series_style_id', 'photograph_id', 'position']);
        $changed = false;

        foreach ($rows as $row) {
            $position = $order[(int) $row->photograph_id] ?? 0;

            if ((int) $row->position !== $position) {
                DB::table('photograph_series_style')
                    ->where('series_style_id', $row->series_style_id)->where('photograph_id', $row->photograph_id)
                    ->update(['position' => $position]);
                $changed = true;
            }
        }

        return $changed;
    }

    private static function textOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
