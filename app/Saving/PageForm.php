<?php

namespace App\Saving;

use App\Enums\PageStatus;
use App\Models\Page;
use App\Rules\RichTextMaxLength;
use App\Support\RichText;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * A page in the studio's editor: title, introduction, main text (rich text)
 * and the short description for search engines (work packages 5 and 9).
 * Pictures in the main text arrive with work package 6 (Page::PICTURES_IN_BODY).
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

    private const EMPTY_BODY = 'Write something in the main text before the page goes on the site.';

    public function fields(): array
    {
        return ['title', 'intro', 'body', 'meta_description'];
    }

    public function rules(Model $record, ValidationLevel $level): array
    {
        $publish = $level === ValidationLevel::Publish;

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
                ...($publish ? [$this->hasWords(...)] : []),
            ],
            'meta_description' => ['nullable', 'string', 'max:'.self::META_DESCRIPTION_MAX],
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

        if (array_key_exists('body', $values)) {
            // Cleaned by the model's cast (App\Casts\CleanRichText) as it is
            // set, so what is compared with the stored text, and stored, is
            // the cleaned text. Saving what is already stored changes nothing.
            $record->body = self::textOrNull($values['body']);
        }

        if (array_key_exists('meta_description', $values)) {
            $record->meta_description = self::textOrNull($values['meta_description']);
        }

        return false;
    }

    public function values(Model $record): array
    {
        return [
            'title' => $record->title,
            'intro' => $record->intro ?? '',
            'body' => $record->body ?? '',
            'meta_description' => $record->meta_description ?? '',
        ];
    }

    public function meta(Model $record): array
    {
        return [
            'status' => $record->status->value,
            'status_label' => $record->status->label(),
            // Made on first publication; the editor shows it once there is one.
            'slug' => $record->slug,
        ];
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

    private static function textOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
