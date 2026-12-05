<?php

namespace App\Saving;

use App\Enums\PageStatus;
use App\Models\Page;
use Illuminate\Database\Eloquent\Model;

/**
 * A page in the studio's editor: title and introduction (work package 5).
 * Work package 9 adds the body and pictures here.
 *
 * @extends RecordForm<Page>
 */
final class PageForm extends RecordForm
{
    public const TITLE_MAX = 120;

    public const INTRO_MAX = 600;

    public function fields(): array
    {
        return ['title', 'intro'];
    }

    public function rules(Model $record, ValidationLevel $level): array
    {
        return [
            'title' => [
                $level === ValidationLevel::Publish ? 'required' : 'nullable',
                'string',
                'max:'.self::TITLE_MAX,
            ],
            'intro' => ['nullable', 'string', 'max:'.self::INTRO_MAX],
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
        ];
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
            $intro = $values['intro'];
            $record->intro = is_string($intro) && $intro !== '' ? $intro : null;
        }

        return false;
    }

    public function values(Model $record): array
    {
        return [
            'title' => $record->title,
            'intro' => $record->intro ?? '',
        ];
    }

    public function meta(Model $record): array
    {
        return [
            'status' => $record->status->value,
            'status_label' => $record->status->label(),
        ];
    }
}
