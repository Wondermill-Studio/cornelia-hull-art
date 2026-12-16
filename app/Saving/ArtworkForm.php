<?php

namespace App\Saving;

use App\Actions\Photos\DescribePhoto;
use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\ReorderPhotos;
use App\Actions\Photos\ReplacePhoto;
use App\Actions\Photos\RestorePhoto;
use App\Actions\Photos\StagedPhotos;
use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PhotoFace;
use App\Enums\PhotoState;
use App\Enums\ReservationState;
use App\Enums\SalesMethod;
use App\Enums\StudioPermission;
use App\Jobs\GenerateThumbnail;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Models\Subject;
use App\Models\User;
use App\Photos\PhotoPresenter;
use App\Photos\PhotoPublisher;
use App\Photos\Thumbnails\ThumbnailCrop;
use App\Photos\Thumbnails\ThumbnailMask;
use App\Rules\DistinctInColumn;
use App\Rules\RichTextMaxLength;
use App\Saving\Concerns\SavesListedPhotos;
use App\Shop\Orders\PieceInTheShop;
use App\Site\PublicCatalog;
use App\Support\ActivityRecorder;
use App\Support\Studio\CollectionCovers;
use App\Support\Studio\ViewOnSite;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A piece in the studio's editor and wizard (work packages 7 and 8): one
 * definition of its fields, both levels of validation and how its whole
 * intended state is written, for App\Saving\RecordSaver (D-082).
 *
 * The fields, as `values` carries them:
 *
 * | Field          | Shape                                                                                   |
 * | -------------- | --------------------------------------------------------------------------------------- |
 * | title, summary, year, medium, support, dimensions, private_note | text; empty is none                    |
 * | description    | rich text (HTML), cleaned by the model's cast                                           |
 * | category_id    | the collection's number, or null (a removed collection only if the piece is in it)      |
 * | subjects       | the numbers of its subjects                                                             |
 * | sales_method   | fixed_price (for sale at a set price) or display_only (shown only, D-178)              |
 * | availability   | not_for_sale, available or sold (on_hold only if the shop set it)                       |
 * | price          | what she typed: "120", "1,200.50", "$85"; empty is none. Stored in whole cents          |
 * | is_featured    | true or false                                                                           |
 * | summary_featured_only | true or false: the sentence is left off the piece's page (D-300)                  |
 * | photos         | its photographs in order, the first the cover: `{id, label, caption, face, alt_text, replaces}`  |
 * | removed_photos | photographs she removed, by number                                                      |
 * | thumbnail      | null, or her authored thumbnail: `{photo_id, crop: {x, y, width, height}, preset, mask, hides_source}` |
 * | prints         | print options in order: `{id (null for a new one), label, price, stock ("" unlimited)}` |
 *
 * Photographs are changed only by the photo actions (App\Actions\Photos), here
 * through their apply() methods under the save's lock. A photograph listed in
 * `photos` that is removed is restored; one with `replaces` takes that
 * photograph's place (ReplacePhoto); staged ones (added while the piece was on
 * the site) become part of the piece (StagedPhotos::adopt). Nothing is removed
 * because it is missing from the list, only because `removed_photos` names it:
 * a photograph that arrived while a save was on its way is never lost.
 *
 * The thumbnail (docs/plans/thumbnail-authoring.md) is a definition only: one
 * of the piece's photographs, the part of it to show as fractions of the
 * photograph, the proportions she chose, an optional mask, and whether that
 * photograph is left out of the piece's ordinary photographs. Null removes
 * it. Saving it never touches a photograph; when the source or the crop
 * changed, the queue makes the new files (App\Jobs\GenerateThumbnail) and the
 * site keeps showing what it showed until they are ready. A definition whose
 * photograph has been removed is kept, dormant, and wakes if it is restored.
 *
 * The editor asks one question of the two selling fields ("Shown only / Not
 * for sale" or "For sale") and sends both; they stay two stored facts, how a
 * piece is offered and whether it can be had, and nothing here rewrites one
 * from the other: a save that sends back what is stored changes neither.
 *
 * A piece on the site is saved at publish level, all or nothing, and only
 * when she presses Save changes; a draft or a hidden piece saves itself, each
 * valid field on its own.
 *
 * @extends RecordForm<Artwork>
 */
final class ArtworkForm extends RecordForm
{
    use SavesListedPhotos;

    public const TITLE_MAX = 160;

    public const SUMMARY_MAX = 300;

    public const YEAR_MAX = 40;

    public const DETAIL_MAX = 120;

    /** Characters a reader sees in the description (markup does not count). */
    public const DESCRIPTION_MAX = 5_000;

    /** A cap on the raw markup, checked before anything is cleaned. */
    public const DESCRIPTION_MARKUP_MAX = 10 * self::DESCRIPTION_MAX;

    public const PRIVATE_NOTE_MAX = 2_000;

    /** The highest price the studio takes, in dollars. */
    public const PRICE_MAX_DOLLARS = 1_000_000;

    public const PHOTOS_MAX = 60;

    public const PRINTS_MAX = 20;

    public const PRINT_LABEL_MAX = 60;

    public const STOCK_MAX = 10_000;

    /** Labels offered for a photograph; she may type any other. */
    public const LABEL_SUGGESTIONS = ['Front', 'Reverse', 'Detail', 'Side', 'Top', 'Signature', 'In a room'];

    private const NOT_A_PRICE = 'The price must be a number, such as 120.';

    private const SAME_PRINT_SIZE = 'Two prints have the same size. Give each a different one.';

    private const FACES_UNREADABLE = 'The front and reverse could not be read. Reload the page.';

    private const THUMBNAIL_UNREADABLE = 'The thumbnail could not be read. Open “Edit thumbnail” and choose it again.';

    private const DECIMAL_COMMA = 'Use a point before the cents, such as 12.50.';

    /**
     * A price as she may type it, in dollars: digits, with commas only
     * between groups of three ("1,200"), and up to two figures of cents after
     * a point. A leading $ and spaces around it are allowed. Anything else,
     * a decimal comma ("12,50") above all, is refused rather than guessed at.
     */
    private const PRICE_PATTERN = '/^(?:\d{1,3}(?:,\d{3})*|\d+)(?:\.\d{1,2})?$/';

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
            'photos', 'removed_photos', 'thumbnail',
            'title', 'category_id', 'subjects', 'summary', 'summary_featured_only',
            'year', 'medium', 'support', 'dimensions', 'description',
            'sales_method', 'availability', 'price', 'prints',
            'is_featured', 'private_note',
        ];
    }

    public function rules(Model $record, ValidationLevel $level): array
    {
        $publish = $level === ValidationLevel::Publish;
        $photoIds = Photograph::withTrashed()->where('artwork_id', $record->id)->pluck('id')->map(intval(...))->all();
        $printIds = PrintOption::query()->where('artwork_id', $record->id)->where('is_active', true)->pluck('id')->map(intval(...))->all();
        $belongs = fn (array $ids, string $message): Closure => function (string $attribute, mixed $value, Closure $fail) use ($ids, $message): void {
            if (! in_array((int) $value, $ids, true)) {
                $fail($message);
            }
        };
        $photo = $belongs($photoIds, 'This photo is not one of this piece’s photos. Reload the page.');

        $availability = array_map(fn (Availability $choice) => $choice->value, Availability::studioChoices());

        // "On hold" is set only by the shop; a piece already on hold may keep it.
        if ($record->availability === Availability::OnHold) {
            $availability[] = Availability::OnHold->value;
        }

        return [
            'title' => [$publish ? 'required' : 'nullable', 'string', 'max:'.self::TITLE_MAX],
            'category_id' => [
                $publish ? 'required' : 'nullable',
                'integer',
                // One of the collections in Site settings; or the removed
                // one the piece is already in, which it keeps until she
                // chooses another (ManageCollections).
                Rule::exists('categories', 'id')->where(fn (QueryBuilder $query) => $query->where(
                    fn (QueryBuilder $query) => $query->whereNull('deleted_at')->orWhere('id', $record->category_id),
                )),
            ],
            'subjects' => ['array', 'max:50'],
            'subjects.*' => ['integer', 'distinct', Rule::exists('subjects', 'id')->whereNull('deleted_at')],
            'summary' => ['nullable', 'string', 'max:'.self::SUMMARY_MAX],
            'year' => ['nullable', 'string', 'max:'.self::YEAR_MAX],
            'medium' => ['nullable', 'string', 'max:'.self::DETAIL_MAX],
            'support' => ['nullable', 'string', 'max:'.self::DETAIL_MAX],
            'dimensions' => ['nullable', 'string', 'max:'.self::DETAIL_MAX],
            'description' => [
                // Stop at the first failure: an over-sized value is never cleaned.
                'bail',
                'nullable',
                'string',
                'max:'.self::DESCRIPTION_MARKUP_MAX,
                new RichTextMaxLength(self::DESCRIPTION_MAX, 'Keep the description to :max characters or fewer.'),
            ],
            'sales_method' => ['required', 'string', Rule::in(array_map(fn (SalesMethod $method) => $method->value, SalesMethod::cases())), $this->buyerAllows($record)],
            'availability' => ['required', 'string', Rule::in($availability), $this->shopAllows($record)],
            'price' => [
                'nullable',
                // A price is needed only of a piece that is for sale at a
                // set price and can be had (Artwork::needsPrice()): one
                // that is shown only needs none, whatever else is chosen.
                ...($publish ? [
                    Rule::when(fn (Fluent $input) => $input->get('availability') === Availability::Available->value
                        && $input->get('sales_method', SalesMethod::FixedPrice->value) === SalesMethod::FixedPrice->value, ['required', $this->isNotFree(...)]),
                ] : []),
                'string',
                'max:20',
                $this->isPrice(...),
            ],
            'is_featured' => ['boolean'],
            'summary_featured_only' => ['boolean'],
            'private_note' => ['nullable', 'string', 'max:'.self::PRIVATE_NOTE_MAX],

            'photos' => ['array', 'max:'.self::PHOTOS_MAX, ...($publish ? ['min:1', $this->hasAPreparedPhoto(...)] : [])],
            'photos.*' => ['array'],
            'photos.*.id' => ['required', 'integer', 'distinct', $photo],
            'photos.*.label' => ['nullable', 'string', 'max:'.(int) config('photos.label_max', 100)],
            'photos.*.caption' => ['nullable', 'string', 'max:'.(int) config('photos.caption_max', 200)],
            'photos.*.face' => ['nullable', 'string', Rule::in(array_column(PhotoFace::cases(), 'value'))],
            'photos.*.alt_text' => [$publish ? 'required' : 'nullable', 'string', 'max:'.(int) config('photos.alt_text_max', 1000)],
            'photos.*.replaces' => ['nullable', 'integer', $photo],
            'removed_photos' => ['array', 'max:200'],
            'removed_photos.*' => ['integer', 'distinct', $photo],

            'thumbnail' => ['nullable', 'array:photo_id,crop,preset,mask,hides_source'],
            'thumbnail.photo_id' => ['required_with:thumbnail', 'integer', $photo],
            'thumbnail.crop' => ['required_with:thumbnail', 'array:x,y,width,height', $this->cropLiesInside(...)],
            'thumbnail.crop.x' => ['required_with:thumbnail', 'numeric', 'min:0', 'max:1'],
            'thumbnail.crop.y' => ['required_with:thumbnail', 'numeric', 'min:0', 'max:1'],
            'thumbnail.crop.width' => ['required_with:thumbnail', 'numeric', 'min:'.ThumbnailCrop::MIN, 'max:1'],
            'thumbnail.crop.height' => ['required_with:thumbnail', 'numeric', 'min:'.ThumbnailCrop::MIN, 'max:1'],
            'thumbnail.preset' => ['required_with:thumbnail', 'string', Rule::in(ArtworkThumbnail::PRESETS)],
            'thumbnail.mask' => ['nullable', 'array:type'],
            'thumbnail.mask.type' => ['required_with:thumbnail.mask', 'string', Rule::in(ThumbnailMask::TYPES)],
            'thumbnail.hides_source' => ['required_with:thumbnail', 'boolean'],

            'prints' => ['array', 'max:'.self::PRINTS_MAX],
            'prints.*' => ['array'],
            'prints.*.id' => ['nullable', 'integer', 'distinct', $belongs($printIds, 'This print is no longer on this piece. Reload the page.')],
            'prints.*.label' => [
                'required',
                'string',
                'max:'.self::PRINT_LABEL_MAX,
                'distinct:ignore_case',
                // As the unique index compares them: "Petite" and "Petité" are one size there.
                new DistinctInColumn('prints', 'label', 'print_options', 'label', self::SAME_PRINT_SIZE),
            ],
            'prints.*.price' => ['required', 'string', 'max:20', $this->isPrice(...), $this->isNotFree(...)],
            'prints.*.stock' => ['nullable', 'string', 'max:10', $this->isStock(...)],
        ];
    }

    /**
     * While the shop holds the original for a buyer, or has sold it, its
     * availability is the shop's to say (App\Shop\PieceAvailability): on
     * hold until the buyer's checkout is settled, Sold once it is paid.
     * Changing it by hand then, to Sold or to anything else, is refused;
     * every other field can still be edited.
     */
    private function shopAllows(Artwork $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            if ($value === $record->availability->value) {
                return;
            }

            $hold = Reservation::query()->where('artwork_id', $record->id)->live()->first();

            if ($hold === null) {
                return;
            }

            $fail($hold->state === ReservationState::Taken
                ? 'This piece was sold through the shop, so it stays Sold.'
                : 'A buyer is paying for this piece right now, so it is on hold. You can change this once their payment has gone through or their time has run out.');
        };
    }

    /**
     * While a buyer is paying for the original it stays for sale: how it is
     * offered cannot be changed under their checkout. Once it is paid for,
     * or the checkout has closed, the choice is hers again (what was sold
     * through the shop stays Sold either way, shopAllows()).
     */
    private function buyerAllows(Artwork $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            if ($value === $record->sales_method->value) {
                return;
            }

            if (Reservation::query()->where('artwork_id', $record->id)->where('state', ReservationState::Held)->exists()) {
                $fail('A buyer is paying for this piece right now, so it stays for sale. You can change this once their payment has gone through or their time has run out.');
            }
        };
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Give the piece a title.',
            'title.string' => 'The title must be words.',
            'title.max' => 'Keep the title to :max characters or fewer.',
            'category_id.required' => 'Choose which collection the piece belongs to.',
            'category_id.integer' => 'Choose one of the collections.',
            'category_id.exists' => 'Choose one of the collections.',
            'subjects.array' => 'Choose subjects from the list.',
            'subjects.max' => 'Choose at most :max subjects.',
            'subjects.*.integer' => 'Choose subjects from the list.',
            'subjects.*.distinct' => 'Each subject can be chosen once.',
            'subjects.*.exists' => 'One of these subjects is no longer in Site settings. Untick it.',
            'summary.string' => 'The short description must be words.',
            'summary.max' => 'Keep the sentence about it to :max characters or fewer.',
            'year.string' => 'The year must be words or numbers, such as 2024 or “about 2010”.',
            'year.max' => 'Keep the year to :max characters or fewer.',
            'medium.string' => 'The medium must be words.',
            'medium.max' => 'Keep “Made with” to :max characters or fewer.',
            'support.string' => 'What it is painted on must be words.',
            'support.max' => 'Keep what it is painted on to :max characters or fewer.',
            'dimensions.string' => 'The size must be words or numbers.',
            'dimensions.max' => 'Keep the size to :max characters or fewer.',
            'description.string' => 'The description must be words.',
            'description.max' => 'The description is too long to save. Keep it to '.number_format(self::DESCRIPTION_MAX).' characters or fewer.',
            'availability.required' => 'Choose whether the piece is for sale.',
            'availability.in' => 'Choose one of the choices for sale.',
            'sales_method.required' => 'Choose whether the original is for sale.',
            'sales_method.string' => 'Choose whether the original is for sale.',
            'sales_method.in' => 'Choose whether the original is for sale.',
            'price.required' => 'Give a price, because the piece is marked Available.',
            'price.string' => self::NOT_A_PRICE,
            'price.max' => self::NOT_A_PRICE,
            'is_featured.boolean' => 'Choose yes or no.',
            'summary_featured_only.boolean' => 'Choose yes or no.',
            'private_note.string' => 'The private note must be words.',
            'private_note.max' => 'Keep the private note to :max characters or fewer.',
            'photos.array' => 'The photos could not be read. Reload the page.',
            'photos.min' => 'Add at least one photo of the piece.',
            'photos.max' => 'A piece can have up to :max photos.',
            'photos.*.array' => 'The photos could not be read. Reload the page.',
            'photos.*.id.required' => 'The photos could not be read. Reload the page.',
            'photos.*.id.integer' => 'The photos could not be read. Reload the page.',
            'photos.*.id.distinct' => 'This photo is in the list twice. Reload the page.',
            'photos.*.label.string' => 'The label must be words.',
            'photos.*.label.max' => 'Keep the label to :max characters or fewer.',
            'photos.*.caption.string' => 'The caption must be words.',
            'photos.*.caption.max' => 'Keep the caption to :max characters or fewer.',
            'photos.*.face.string' => self::FACES_UNREADABLE,
            'photos.*.face.in' => self::FACES_UNREADABLE,
            'photos.*.alt_text.required' => 'Describe what this photo shows, for people who cannot see it.',
            'photos.*.alt_text.string' => 'The description of the photo must be words.',
            'photos.*.alt_text.max' => 'Keep the description of the photo to :max characters or fewer.',
            'photos.*.replaces.integer' => 'The photos could not be read. Reload the page.',
            'removed_photos.array' => 'The removed photos could not be read. Reload the page.',
            'removed_photos.max' => 'The removed photos could not be read. Reload the page.',
            'removed_photos.*.integer' => 'The removed photos could not be read. Reload the page.',
            'removed_photos.*.distinct' => 'The removed photos could not be read. Reload the page.',
            'thumbnail.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.crop.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.crop.*.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.mask.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.mask.type.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.photo_id.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.preset.*' => self::THUMBNAIL_UNREADABLE,
            'thumbnail.hides_source.*' => self::THUMBNAIL_UNREADABLE,
            'prints.array' => 'The prints could not be read. Reload the page.',
            'prints.max' => 'A piece can offer up to :max prints.',
            'prints.*.array' => 'The prints could not be read. Reload the page.',
            'prints.*.id.integer' => 'The prints could not be read. Reload the page.',
            'prints.*.id.distinct' => 'The prints could not be read. Reload the page.',
            'prints.*.label.required' => 'Say what this print is, such as “A4” or “Small, 20 x 25 cm”.',
            'prints.*.label.string' => 'The print’s size must be words.',
            'prints.*.label.max' => 'Keep the print’s size to :max characters or fewer.',
            'prints.*.label.distinct' => self::SAME_PRINT_SIZE,
            'prints.*.price.required' => 'Give this print a price.',
            'prints.*.price.string' => self::NOT_A_PRICE,
            'prints.*.price.max' => self::NOT_A_PRICE,
            'prints.*.stock.string' => 'How many there are must be a whole number, such as 10, or left empty.',
            'prints.*.stock.max' => 'How many there are must be a whole number, such as 10, or left empty.',
        ];
    }

    public function levelFor(Model $record): ValidationLevel
    {
        return $record->status === ListingStatus::Published ? ValidationLevel::Publish : ValidationLevel::Draft;
    }

    public function apply(Model $record, array $values): bool
    {
        foreach (['title', 'summary', 'year', 'medium', 'support', 'dimensions', 'private_note'] as $field) {
            if (array_key_exists($field, $values)) {
                $text = self::textOrNull($values[$field]);
                // A draft may be saved before it has a title; the column is not null.
                $record->setAttribute($field, $field === 'title' ? (string) $text : $text);
            }
        }

        if (array_key_exists('description', $values)) {
            // Cleaned by the model's cast as it is set, so what is compared
            // with the stored text, and stored, is the cleaned text.
            $record->description = self::textOrNull($values['description']);
        }

        if (array_key_exists('category_id', $values)) {
            $record->category_id = is_numeric($values['category_id']) ? (int) $values['category_id'] : null;
        }

        if (array_key_exists('availability', $values) && is_string($values['availability'])) {
            $record->availability = Availability::from($values['availability']);
        }

        if (array_key_exists('sales_method', $values) && is_string($values['sales_method'])) {
            $record->sales_method = SalesMethod::from($values['sales_method']);
        }

        if (array_key_exists('price', $values)) {
            $record->price_cents = self::cents($values['price']);
        }

        if (array_key_exists('is_featured', $values)) {
            $record->is_featured = (bool) $values['is_featured'];
        }

        if (array_key_exists('summary_featured_only', $values)) {
            $record->summary_featured_only = (bool) $values['summary_featured_only'];
        }

        $related = false;

        if (array_key_exists('subjects', $values)) {
            $related = $this->applySubjects($record, (array) $values['subjects']);
        }

        if (array_key_exists('prints', $values)) {
            $related = $this->applyPrints($record, array_values((array) $values['prints'])) || $related;
        }

        if (array_key_exists('photos', $values) || array_key_exists('removed_photos', $values)) {
            $related = $this->applyPhotos(
                $record,
                array_key_exists('photos', $values) ? array_values((array) $values['photos']) : null,
                array_values(array_map(intval(...), (array) ($values['removed_photos'] ?? []))),
            ) || $related;
        }

        // After the photographs: its source may be one this save adopts,
        // restores or puts in another's place.
        if (array_key_exists('thumbnail', $values)) {
            $related = $this->applyThumbnail($record, $values['thumbnail']) || $related;
        }

        // A saved change to a piece on the site is worth a line in the log;
        // a draft's autosaves are not.
        if ($record->isOnSite() && ($related || $record->isDirty())) {
            ActivityRecorder::record(ActivityAction::Changed, $record, $record->photoOwnerLabel());
        }

        return $related;
    }

    public function values(Model $record): array
    {
        $photos = Photograph::query()->of($record)->where('state', PhotoState::Live)->inOrder()->get();
        // A side is only ever one of a pair (SavesListedPhotos::applyFaces).
        $paired = self::hasBothFaces($photos);

        return [
            'photos' => $photos
                ->map(fn (Photograph $photo) => [
                    'id' => $photo->id,
                    'label' => $photo->label ?? '',
                    'caption' => $photo->caption ?? '',
                    'face' => $paired ? $photo->face?->value : null,
                    'alt_text' => $photo->alt_text ?? '',
                    'replaces' => null,
                ])->values()->all(),
            'removed_photos' => [],
            'thumbnail' => self::thumbnailValues(ArtworkThumbnail::query()->where('artwork_id', $record->id)->first()),
            'title' => $record->title,
            'category_id' => $record->category_id,
            'subjects' => $record->subjects()->pluck('subjects.id')->map(intval(...))->sort()->values()->all(),
            'summary' => $record->summary ?? '',
            'summary_featured_only' => $record->summary_featured_only,
            'year' => $record->year ?? '',
            'medium' => $record->medium ?? '',
            'support' => $record->support ?? '',
            'dimensions' => $record->dimensions ?? '',
            'description' => $record->description ?? '',
            'sales_method' => $record->sales_method->value,
            'availability' => $record->availability->value,
            'price' => self::dollars($record->price_cents),
            'prints' => $record->printOptions()->where('is_active', true)->get()
                ->map(fn (PrintOption $option) => [
                    'id' => $option->id,
                    'label' => $option->label,
                    'price' => self::dollars($option->price_cents),
                    'stock' => $option->stock === null ? '' : (string) $option->stock,
                ])->values()->all(),
            'is_featured' => $record->is_featured,
            'private_note' => $record->private_note ?? '',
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
            // Every photograph of the piece as the photo field shows it:
            // live and staged in order, and the removed ones.
            'photo_details' => ['photos' => $photos['photos'], 'removed' => $photos['removed']],
            // How the authored thumbnail's files stand, for the thumbnail field.
            'thumbnail_state' => self::thumbnailState($record),
            // "Turn it over": whether the piece has its two sides, whether
            // the home page chooses from it now, and from how many pieces.
            'turn_it_over' => self::turnItOver($record),
            // The cover of its collection on the home page (D-305).
            'collection_cover' => self::collectionCover($record),
            // What the shop is doing with the piece: a hold or a sale of
            // the original, and what was sold of each print size.
            // Its page on the site, or why there is none to open.
            'site' => ViewOnSite::of($record),
            'shop' => PieceInTheShop::of($record, ($viewer = Auth::user()) instanceof User ? $viewer : null),
        ];
    }

    /**
     * Once committed, every photograph of the piece is brought into line
     * with the publication boundary (the actions have each asked for their
     * own photographs already; this covers the whole piece once more).
     */
    public function afterCommit(Model $record): void
    {
        app(PhotoPublisher::class)->syncOwner($record);
    }

    /**
     * Whether these photographs hold a front and a reverse.
     *
     * @param  iterable<Photograph>  $photos  Photographs that are part of one piece.
     */
    public static function hasBothFaces(iterable $photos): bool
    {
        $found = [];

        foreach ($photos as $photo) {
            if ($photo->face !== null && $photo->state === PhotoState::Live && ! $photo->trashed()) {
                $found[$photo->face->value] = true;
            }
        }

        return count($found) === count(PhotoFace::cases());
    }

    /**
     * Where the piece stands with the home page's "Turn it over" (D-297):
     * `chosen`, it has a front and a reverse; `on_home_page`, it is one of
     * the pieces the home page chooses from now; `pieces`, how many those
     * are.
     *
     * @return array{chosen: bool, on_home_page: bool, pieces: int}
     */
    public static function turnItOver(Artwork $record): array
    {
        $catalog = app(PublicCatalog::class);

        return [
            'chosen' => self::hasBothFaces(Photograph::query()->of($record)->get()),
            'on_home_page' => $catalog->turnItOverPieces()->whereKey($record->id)->exists(),
            'pieces' => $catalog->turnItOverCount(),
        ];
    }

    /**
     * Whether she chose the piece as its collection's cover, and whether
     * whoever is looking may change that. The rest is asked for only when
     * she presses the button (CollectionCoverController), not at each save.
     *
     * `in_use` is false while her choice cannot be shown and another piece
     * stands in for it (PublicCatalog::covers()).
     *
     * @return array{collection: array{id: int, name: string}|null, is_cover: bool, in_use: bool, can_choose: bool}
     */
    public static function collectionCover(Artwork $record): array
    {
        $collection = $record->category_id !== null ? Category::query()->find($record->category_id) : null;
        $viewer = Auth::user();
        $isCover = CollectionCovers::isChosen($record, $collection);

        return [
            'collection' => $collection !== null ? ['id' => $collection->id, 'name' => $collection->name] : null,
            'is_cover' => $isCover,
            'in_use' => $isCover && $collection !== null && app(PublicCatalog::class)->coverChoices($collection)->whereKey($record->id)->exists(),
            'can_choose' => $viewer instanceof User && $viewer->holds(StudioPermission::ManageSiteSettings),
        ];
    }

    /**
     * The stored thumbnail as the editor's `thumbnail` value.
     *
     * @return array{photo_id: int, crop: array{x: float, y: float, width: float, height: float}, preset: string, mask: array{type: string}|null, hides_source: bool}|null
     */
    private static function thumbnailValues(?ArtworkThumbnail $thumbnail): ?array
    {
        if ($thumbnail === null) {
            return null;
        }

        return [
            'photo_id' => $thumbnail->photograph_id,
            'crop' => $thumbnail->crop()->toArray(),
            'preset' => in_array($thumbnail->preset, ArtworkThumbnail::PRESETS, true) ? $thumbnail->preset : 'free',
            'mask' => $thumbnail->knownMask(),
            'hides_source' => $thumbnail->hides_source,
        ];
    }

    /**
     * Whether the thumbnail's files have been made: `state` is none,
     * pending, regenerating, ready or failed; `message`, in her words, why
     * they could not be; `try_again_url` and `status_url` the studio's own
     * routes for it.
     *
     * @return array{state: string, message: string|null, try_again_url: string, status_url: string}
     */
    public static function thumbnailState(Artwork $record): array
    {
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $record->id)->first();

        return [
            'state' => $thumbnail === null ? 'none' : $thumbnail->render_state->value,
            'message' => match (true) {
                $thumbnail === null || $thumbnail->render_error === null => null,
                $thumbnail->hasRender() => (string) __('photos.thumbnail.kept.'.$thumbnail->render_error),
                default => (string) __('photos.thumbnail.failed.'.$thumbnail->render_error),
            },
            'try_again_url' => route('studio.artwork.thumbnail.try-again', ['artwork' => $record->id]),
            'status_url' => route('studio.artwork.thumbnail.show', ['artwork' => $record->id]),
        ];
    }

    /**
     * Brings the piece's thumbnail to what she sent: none (null removes
     * it), or the definition. Under the save's lock. The source photograph
     * is named, never read or written here; new files are asked of the
     * queue only when the source or the crop changed.
     */
    private function applyThumbnail(Artwork $record, mixed $sent): bool
    {
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $record->id)->lockForUpdate()->first();

        if ($sent === null) {
            if ($thumbnail === null) {
                return false;
            }

            $token = $thumbnail->public_token;
            $artworkId = $thumbnail->artwork_id;
            $thumbnail->delete();
            // Its files are regenerable and no longer anyone's: the public
            // copies go at once, the private ones with them.
            DB::afterCommit(fn () => rescue(fn () => app(PhotoPublisher::class)->forgetThumbnail($artworkId, $token)));

            return true;
        }

        // Validated above; anything else is left as it is rather than guessed at.
        if (! is_array($sent) || ! is_numeric($sent['photo_id'] ?? null) || ! is_array($sent['crop'] ?? null)) {
            return false;
        }

        $thumbnail ??= (new ArtworkThumbnail)->forceFill(['artwork_id' => $record->id]);
        $preset = $sent['preset'] ?? null;

        $thumbnail->forceFill([
            'photograph_id' => (int) $sent['photo_id'],
            ...Arr::mapWithKeys(ThumbnailCrop::fromArray($sent['crop'])->toArray(), fn (float $value, string $key) => ['crop_'.$key => $value]),
            'preset' => is_string($preset) && in_array($preset, ArtworkThumbnail::PRESETS, true) ? $preset : 'free',
            'mask' => ThumbnailMask::normalize($sent['mask'] ?? null),
            'hides_source' => (bool) ($sent['hides_source'] ?? false),
        ]);

        $changed = ! $thumbnail->exists || $thumbnail->isDirty();

        if ($changed) {
            $thumbnail->save();
        }

        // New files only when what they are cut from changed, and only
        // while there is a photograph to cut them from.
        $waiting = in_array($thumbnail->render_state->value, ['pending', 'regenerating'], true);
        $source = Photograph::query()->of($record)->whereKey($thumbnail->photograph_id)->exists();

        if ($source && ! $thumbnail->isCurrent() && ($changed || ! $waiting) && $thumbnail->render_error === null) {
            GenerateThumbnail::queueFor($thumbnail);
        }

        return $changed;
    }

    /**
     * The crop is a rectangle inside the photograph: its far edges do not
     * pass 1 (a hair is allowed for rounding; it is fitted when stored).
     */
    private function cropLiesInside(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        $number = fn (string $key): float => is_numeric($value[$key] ?? null) ? (float) $value[$key] : 0.0;

        if ($number('x') + $number('width') > 1.001 || $number('y') + $number('height') > 1.001) {
            $fail(self::THUMBNAIL_UNREADABLE);
        }
    }

    /**
     * Whole cents from what she typed ("1,200.50", "$85", "120"), or null
     * when it is empty or not a price (PRICE_PATTERN). A price too large
     * to count in cents is null too; isPrice() calls it over the limit.
     */
    public static function cents(mixed $value): ?int
    {
        $text = self::priceText($value);

        if ($text === null || preg_match(self::PRICE_PATTERN, $text) !== 1) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '', $text)), 2, '');

        if (strlen(ltrim($whole, '0')) > 12) {
            return null;
        }

        return ((int) $whole) * 100 + (int) str_pad($fraction, 2, '0');
    }

    /**
     * What she typed without a leading $ and the spaces around it, or null
     * when it is empty or not text.
     */
    private static function priceText(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/^[\s\x{00A0}]*\$?[\s\x{00A0}]*|[\s\x{00A0}]+$/u', '', (string) $value));

        return $text === '' ? null : $text;
    }

    /**
     * "120" for 12000 cents, "120.50" for 12050; "" for none.
     */
    public static function dollars(?int $cents): string
    {
        if ($cents === null) {
            return '';
        }

        return $cents % 100 === 0
            ? (string) intdiv($cents, 100)
            : sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function isPrice(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $text = self::priceText($value);
        $limit = 'The price must be '.number_format(self::PRICE_MAX_DOLLARS).' or less.';

        if ($text === null || preg_match(self::PRICE_PATTERN, $text) !== 1) {
            $fail(preg_match('/^\d+,\d{1,2}$/', (string) $text) === 1 ? self::DECIMAL_COMMA : self::NOT_A_PRICE);

            return;
        }

        $cents = self::cents($text);

        if ($cents === null || $cents > self::PRICE_MAX_DOLLARS * 100) {
            $fail($limit);
        }
    }

    /**
     * A piece marked Available, and a print, are sold for something: 0 is
     * not a price. (An empty price is required_if's, or required's.)
     */
    private function isNotFree(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::cents($value) !== 0) {
            return;
        }

        if (str_starts_with($attribute, 'prints.')) {
            $fail('Give this print a price above 0.');

            return;
        }

        $fail('Give a price above 0, because the piece is marked Available.');
    }

    private function isStock(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (preg_match('/^\d{1,5}$/', trim((string) $value)) !== 1 || (int) $value > self::STOCK_MAX) {
            $fail('How many there are must be a whole number, such as 10, or left empty for no limit.');
        }
    }

    /**
     * @param  array<int, mixed>  $sent
     */
    private function applySubjects(Artwork $record, array $sent): bool
    {
        $wanted = array_values(array_unique(array_map(intval(...), $sent)));
        // Only subjects still in Site settings: a piece keeps its tag of a
        // removed subject, so restoring the subject brings the tag back.
        $current = $record->subjects()->pluck('subjects.id')->map(intval(...))->all();
        $detach = array_values(array_diff($current, $wanted));
        $attach = array_values(array_diff($wanted, $current));

        if ($detach !== []) {
            $record->subjects()->detach($detach);
        }

        if ($attach !== []) {
            $record->subjects()->attach(Subject::query()->whereKey($attach)->pluck('id')->all());
        }

        return $detach !== [] || $attach !== [];
    }

    /**
     * Brings the piece's print options to the list: updates those it names,
     * adds new ones, removes the rest, in the order given.
     *
     * A print size that an order names, or that a buyer holds at this
     * moment, is never deleted: removed from the list, it is taken off
     * sale (`is_active`) and its row is kept, so that the order and the
     * hold still say what they are of, and what is held of it still
     * counts. It is no longer listed here or offered on the site. The same
     * size added again later is that row, put back on sale.
     *
     * @param  list<mixed>  $rows
     */
    private function applyPrints(Artwork $record, array $rows): bool
    {
        $all = PrintOption::query()->where('artwork_id', $record->id)->lockForUpdate()->get()->keyBy('id');
        $existing = $all->where('is_active', true);
        $retired = $all->where('is_active', false);
        $rows = array_map(fn ($row) => (array) $row, $rows);
        $named = array_filter(array_map(fn (array $row) => is_numeric($row['id'] ?? null) ? (int) $row['id'] : null, $rows));
        $keep = [];
        $changed = false;
        $pending = [];

        foreach ($rows as $position => $row) {
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : null;
            $label = Str::lower(trim((string) ($row['label'] ?? '')));
            $option = $id !== null ? $existing->get($id) : null;

            // A print the editor added has no number until it reloads, so
            // each save sends it without one: the stored print of the same
            // size is that print, not a second one. That holds too for a
            // size that was taken off sale and is offered again.
            $sameSize = fn (PrintOption $stored) => Str::lower($stored->label) === $label
                && ! in_array($stored->id, $named, true)
                && ! in_array($stored->id, $keep, true);
            $option ??= $existing->first($sameSize);
            $option ??= $retired->first($sameSize);
            $option ??= new PrintOption(['artwork_id' => $record->id]);

            $option->forceFill([
                'label' => trim((string) ($row['label'] ?? '')),
                'price_cents' => (int) self::cents($row['price'] ?? null),
                'stock' => ($stock = trim((string) ($row['stock'] ?? ''))) === '' ? null : (int) $stock,
                'sort_order' => $position,
                'is_active' => true,
            ]);

            if ($option->exists) {
                $keep[] = $option->id;
            }

            $pending[] = $option;
        }

        $gone = $existing->keys()->diff($keep)->all();

        if ($gone !== []) {
            // Read under the piece's lock, which a checkout takes before
            // it holds one of its print sizes.
            $ordered = [
                ...Reservation::query()->whereIn('print_option_id', $gone)->distinct()->pluck('print_option_id')->all(),
                ...OrderItem::query()->whereIn('print_option_id', $gone)->distinct()->pluck('print_option_id')->all(),
            ];
            $keptOffSale = array_values(array_intersect($gone, array_map(intval(...), $ordered)));

            PrintOption::query()->whereKey($keptOffSale)->update(['is_active' => false]);
            PrintOption::query()->whereKey(array_diff($gone, $keptOffSale))->delete();
            $changed = true;
        }

        // Labels are unique per piece: two rows that swap labels would
        // collide half way, so changed labels are moved aside first.
        foreach ($pending as $option) {
            if ($option->exists && $option->isDirty('label')) {
                PrintOption::query()->whereKey($option->id)->update(['label' => '~'.$option->id.'~'.Str::random(8)]);
            }
        }

        // So would a label that a size kept off sale still has. Its row
        // gives the label up: an order keeps its own copy of the words.
        // Compared as the unique index compares them.
        $labels = array_map(fn (PrintOption $option): string => $option->label, $pending);
        $offSale = PrintOption::query()->where('artwork_id', $record->id)->where('is_active', false)
            ->whereNotIn('id', $keep)->whereIn('label', $labels)->pluck('id');

        foreach ($offSale as $id) {
            PrintOption::query()->whereKey($id)->update(['label' => '~'.$id.'~'.Str::random(8)]);
        }

        foreach ($pending as $option) {
            if (! $option->exists || $option->isDirty()) {
                $option->save();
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
