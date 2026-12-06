<?php

namespace App\Saving;

use App\Actions\Photos\DescribePhoto;
use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\ReorderPhotos;
use App\Actions\Photos\RestorePhoto;
use App\Actions\Photos\StagedPhotos;
use App\Enums\PageStatus;
use App\Enums\PhotoState;
use App\Models\Page;
use App\Models\Photograph;
use App\Pages\PageBodyRenderer;
use App\Photos\PhotoPresenter;
use App\Photos\PhotoPublisher;
use App\Rules\RichTextMaxLength;
use App\Support\PictureNodes;
use App\Support\RichText;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * A page in the studio's editor: title, introduction, main text (rich text)
 * with its pictures, and the short description for search engines (work
 * packages 5 and 9).
 *
 * The fields, as `values` carries them:
 *
 * | Field            | Shape                                                                                |
 * | ---------------- | ------------------------------------------------------------------------------------ |
 * | title, intro, meta_description | text; empty is none                                                    |
 * | body             | rich text (HTML); pictures in it as `<figure data-photo="12"></figure>` (PictureNodes) |
 * | pictures         | the pictures the text places, in its order: `{id, alt_text}` (what the picture shows) |
 * | removed_pictures | pictures the editor had in the text and took out, by number                          |
 *
 * Pictures follow the saved text, the way a piece's photographs follow its
 * list (App\Saving\ArtworkForm, D-129), through the photo actions under the
 * save's lock:
 *
 * - a picture the text places that was removed comes back (RestorePhoto:
 *   she put it back, or undid taking it out);
 * - a picture the text places that is staged (added while the page was on
 *   the site) becomes part of the page (StagedPhotos::adopt), so on a page
 *   on the site it goes public only with Save changes;
 * - a picture the saved text placed before, or that `removed_pictures`
 *   names, and that the text no longer places, is removed: a soft delete,
 *   listed under "Removed pictures" with Put back. Never deleted.
 *
 * A picture that arrived while a save was on its way, and was never in the
 * text, is left alone: nothing is removed only because it is missing. None
 * of this happens unless the main text itself is saved (in a draft, a main
 * text refused by validation leaves every picture as it was).
 *

 * @extends RecordForm<Page>
 */
final class PageForm extends RecordForm
{
    public const TITLE_MAX = 120;

    public const INTRO_MAX = 600;

    /**
     * The main text's limit, in characters a reader sees (markup does not
     * count). About 3,000 words: far more than an About page needs, and short
     * enough that nothing pasted by mistake (a whole book) is stored. The
     * editor's counter is given this same number by PageController::edit.
     */
    public const BODY_MAX = 20_000;

    /**
     * A cap on the main text's raw markup, checked before anything is
     * cleaned or counted, so nothing huge is ever parsed. Ten times the
     * limit: far more markup than the editor makes for that much text.
     */
    public const BODY_MARKUP_MAX = 10 * self::BODY_MAX;

    /** Search engines show about this much under a page's name. */
    public const META_DESCRIPTION_MAX = 160;

    /** As many pictures as a page can place. */
    public const PICTURES_MAX = 60;

    private const EMPTY_BODY = 'Write something in the main text before the page goes on the site.';

    private const UNREADABLE = 'The pictures could not be read. Reload the page.';

    public function __construct(
        private readonly DescribePhoto $describe,
        private readonly RemovePhoto $remove,
        private readonly RestorePhoto $restore,
        private readonly ReorderPhotos $reorder,
        private readonly StagedPhotos $staged,
    ) {}

    public function fields(): array
    {
        return ['title', 'intro', 'body', 'meta_description', 'pictures', 'removed_pictures'];
    }

    public function rules(Model $record, ValidationLevel $level): array
    {
        $publish = $level === ValidationLevel::Publish;
        // Its own photographs, removed ones too (placing one puts it back).
        $own = array_values(Photograph::withTrashed()->of($record)->pluck('id')->map(intval(...))->all());
        $isOwn = function (string $attribute, mixed $value, Closure $fail) use ($own): void {
            if (! in_array((int) $value, $own, true)) {
                $fail('This picture is not one of this page’s pictures. Reload the page.');
            }
        };

        return [
            'title' => [$publish ? 'required' : 'nullable', 'string', 'max:'.self::TITLE_MAX],
            'intro' => ['nullable', 'string', 'max:'.self::INTRO_MAX],
            'body' => [
                // Stop at the first failure: an over-sized value is never cleaned.
                'bail',
                $publish ? 'required' : 'nullable',
                'string',
                'max:'.self::BODY_MARKUP_MAX,
                new RichTextMaxLength(self::BODY_MAX, 'Keep the main text to :max characters or fewer.'),
                $this->placesOwnPictures($own),
                ...($publish ? [$this->hasWords(...)] : []),
            ],
            'meta_description' => ['nullable', 'string', 'max:'.self::META_DESCRIPTION_MAX],
            'pictures' => ['array', 'max:'.self::PICTURES_MAX, ...($publish ? [$this->listsEveryPicture()] : [])],
            'pictures.*' => ['array'],
            'pictures.*.id' => ['required', 'integer', 'distinct', $isOwn],
            'pictures.*.alt_text' => [$publish ? 'required' : 'nullable', 'string', 'max:'.(int) config('photos.alt_text_max', 1000)],
            'removed_pictures' => ['array', 'max:200'],
            'removed_pictures.*' => ['integer', 'distinct', $isOwn],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Give the page a title.',
            'title.string' => 'The title must be words.',
            'title.max' => 'Keep the title to :max characters or fewer.',
            'intro.string' => 'The introduction must be words.',
            'intro.max' => 'Keep the introduction to :max characters or fewer.',
            'body.required' => self::EMPTY_BODY,
            'body.string' => 'The main text must be words.',
            'body.max' => 'The main text is too long to save. Keep it to '.number_format(self::BODY_MAX).' characters or fewer.',
            'meta_description.string' => 'The description for search engines must be words.',
            'meta_description.max' => 'Keep the description for search engines to :max characters or fewer.',
            'pictures.array' => self::UNREADABLE,
            'pictures.max' => 'A page can have up to :max pictures.',
            'pictures.*.array' => self::UNREADABLE,
            'pictures.*.id.required' => self::UNREADABLE,
            'pictures.*.id.integer' => self::UNREADABLE,
            'pictures.*.id.distinct' => 'This picture is in the text twice. Take one of them out.',
            'pictures.*.alt_text.required' => 'Say what this picture shows, for people who cannot see it.',
            'pictures.*.alt_text.string' => 'What the picture shows must be words.',
            'pictures.*.alt_text.max' => 'Keep what the picture shows to :max characters or fewer.',
            'removed_pictures.array' => self::UNREADABLE,
            'removed_pictures.max' => self::UNREADABLE,
            'removed_pictures.*.integer' => self::UNREADABLE,
            'removed_pictures.*.distinct' => self::UNREADABLE,
        ];
    }

    public function attributes(): array
    {
        return ['body' => 'main text'];
    }

    public function levelFor(Model $record): ValidationLevel
    {
        return $record->status === PageStatus::Draft ? ValidationLevel::Draft : ValidationLevel::Publish;
    }

    public function apply(Model $record, array $values): bool
    {
        if (array_key_exists('title', $values)) {
            // A draft may be saved before it has a title; the column is not null.
            $title = $values['title'];
            $record->title = is_string($title) ? $title : '';
        }

        if (array_key_exists('intro', $values)) {
            $record->intro = self::textOrNull($values['intro']);
        }

        if (array_key_exists('meta_description', $values)) {
            $record->meta_description = self::textOrNull($values['meta_description']);
        }

        $before = $this->photoRows($record);

        if (array_key_exists('body', $values)) {
            $this->applyBody($record, $values['body'], array_values(array_map(intval(...), (array) ($values['removed_pictures'] ?? []))));
        }

        if (array_key_exists('pictures', $values)) {
            $this->applyDescriptions($record, array_values((array) $values['pictures']));
        }

        return $before !== $this->photoRows($record);
    }

    public function values(Model $record): array
    {
        // Every own picture the text places, a removed one too: saving the
        // text as it is puts that one back (applyBody), so it must be listed
        // and described like the others.
        $placed = PictureNodes::ids($record->body);
        $photos = Photograph::withTrashed()->of($record)->whereKey($placed)->get()->keyBy('id');

        return [
            'title' => $record->title,
            'intro' => $record->intro ?? '',
            'body' => $record->body ?? '',
            'meta_description' => $record->meta_description ?? '',
            'pictures' => array_values(array_map(fn (int $id): array => [
                'id' => $id,
                'alt_text' => $photos->get($id)->alt_text ?? '',
            ], array_filter($placed, fn (int $id): bool => $photos->has($id)))),
            'removed_pictures' => [],
        ];
    }

    public function meta(Model $record): array
    {
        $photos = PhotoPresenter::all($record);

        return [
            'status' => $record->status->value,
            'status_label' => $record->status->label(),
            // Made on first publication; the editor shows it once there is one.
            'slug' => $record->slug,
            // Every picture of the page as the editor shows it: those not
            // removed, in order, and the removed ones (studio addresses only).
            'photo_details' => ['photos' => $photos['photos'], 'removed' => $photos['removed']],
            // "How it will look": the saved text, its pictures through the
            // studio's private routes.
            'preview' => app(PageBodyRenderer::class)->forStudio($record),
        ];
    }

    /**
     * Once committed, every picture of the page is brought into line with
     * the publication boundary: only a picture the saved text places may be
     * public (PhotoPublisher::shouldBePublic).
     */
    public function afterCommit(Model $record): void
    {
        app(PhotoPublisher::class)->syncOwner($record);
    }

    /**
     * Publish level: the main text must have words a reader would see, not
     * only empty lines, spaces (non-breaking ones too) or markup.
     */
    private function hasWords(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $text = html_entity_decode(strip_tags(RichText::clean($value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match('/[^\s\x{00A0}\x{200B}\x{FEFF}]/u', $text) !== 1) {
            $fail(self::EMPTY_BODY);
        }
    }

    /**
     * Main text: a refusal when it places a photograph that is not this
     * page's (another page's, a piece's, or none at all).
     *
     * @param  list<int>  $own
     */
    private function placesOwnPictures(array $own): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($own): void {
            if (is_string($value) && array_diff(RichText::photoIds($value), $own) !== []) {
                $fail('A picture in the main text is not one of this page’s pictures. Take it out, then add it again with Add a picture.');
            }
        };
    }

    /**
     * Publish level: every picture the main text places is in `pictures`,
     * so none goes on the site without being described. The editor always
     * sends them all; this stops a save that does not.
     */
    private function listsEveryPicture(): ValidationRule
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
                $body = $this->data['body'] ?? null;
                $listed = array_map(fn ($item) => is_array($item) && is_numeric($item['id'] ?? null) ? (int) $item['id'] : 0, is_array($value) ? $value : []);

                if (is_string($body) && array_diff(RichText::photoIds($body), $listed) !== []) {
                    $fail('The pictures could not be read. Reload the page.');
                }
            }
        };
    }

    /**
     * Writes the main text and brings the pictures into line with it: the
     * order of the steps lets the cast (which keeps only pictures of this
     * page that are not removed) keep one she put back.
     *
     * @param  list<int>  $removed  `removed_pictures`
     */
    private function applyBody(Page $record, mixed $body, array $removed): void
    {
        $text = self::textOrNull($body);
        $before = PictureNodes::ids($record->getRawOriginal('body'));
        $asked = RichText::photoIds($text);

        // 1. Put back: a removed picture the text places again.
        foreach (Photograph::onlyTrashed()->of($record)->whereKey($asked)->get() as $photo) {
            $this->restore->apply($record, $photo);
        }

        // 2. The text, cleaned by the model's cast as it is set, so what is
        // compared with the stored text, and stored, is the cleaned text.
        // Saving what is already stored changes nothing.
        $record->body = $text;
        $placed = PictureNodes::ids($record->body);

        // 3. Staged pictures the text places become part of the page.
        $staged = array_values(Photograph::query()->of($record)->whereKey($placed)->where('state', PhotoState::Staged)->pluck('id')->map(intval(...))->all());

        if ($staged !== []) {
            $this->staged->adopt($record, $staged);
        }

        // 4. Taken out of the text: removed, recoverable.
        $gone = array_values(array_diff(array_unique([...$before, ...$removed]), $placed));

        foreach (Photograph::query()->of($record)->whereKey($gone)->get() as $photo) {
            $this->remove->apply($record, $photo);
        }

        // 5. The order of the text, then any picture not in it.
        $current = Photograph::query()->of($record)->inOrder()->pluck('id')->map(intval(...))->all();
        $order = [...array_values(array_intersect($placed, $current)), ...array_values(array_diff($current, $placed))];

        if ($order !== $current) {
            $this->reorder->apply($record, $order);
        }
    }

    /**
     * What each picture the text places shows, as she typed it.
     *
     * @param  list<mixed>  $items
     */
    private function applyDescriptions(Page $record, array $items): void
    {
        $placed = PictureNodes::ids($record->body);

        foreach ($items as $item) {
            $item = (array) $item;
            $id = is_numeric($item['id'] ?? null) ? (int) $item['id'] : 0;

            if (! in_array($id, $placed, true)) {
                continue;
            }

            $photo = Photograph::query()->of($record)->whereKey($id)->first();
            $alt = self::tidy($item['alt_text'] ?? null);

            if ($photo !== null && $photo->alt_text !== $alt) {
                $this->describe->apply($record, $photo, $photo->label, $alt);
            }
        }
    }

    /**
     * What a save can change about the page's pictures, to tell whether it
     * changed anything.
     *
     * @return array<int, array<string, mixed>>
     */
    private function photoRows(Page $record): array
    {
        return Photograph::withTrashed()->of($record)->orderBy('id')->get()
            ->map(fn (Photograph $photo) => Arr::only($photo->getAttributes(), ['id', 'state', 'position', 'alt_text', 'deleted_at']))
            ->values()->all();
    }

    private static function tidy(mixed $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', is_string($text) ? $text : ''));

        return $text === '' ? null : $text;
    }

    private static function textOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
