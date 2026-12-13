<?php

namespace App\Http\Requests\Site;

use App\Http\Controllers\Site\CommissionController;
use App\Http\Controllers\Site\ContactController;
use App\Shop\Requests\CommissionForm;
use App\Shop\Requests\RequestText;
use App\Support\SiteSettings;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The guided commission form (App\Shop\Requests\CommissionForm): a few
 * fixed questions and a description. A choice is sent as its key and kept
 * as the words the visitor was shown.
 */
class SendCommissionRequest extends SendRequestForm
{
    protected function mustExist(): void
    {
        if (! app(SiteSettings::class)->commissionsEnabled()) {
            throw new NotFoundHttpException;
        }
    }

    protected function messageMax(): int
    {
        return RequestText::COMMISSION_MESSAGE_MAX;
    }

    protected function messageRequired(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->merge([
            'subject' => RequestText::tidyLine($this->input('subject')),
            'occasion' => RequestText::tidyLine($this->input('occasion')),
            'needed_by' => is_string($this->input('needed_by')) && trim($this->input('needed_by')) !== '' ? trim($this->input('needed_by')) : null,
            'size' => $this->input('size') === '' ? null : $this->input('size'),
            'budget' => $this->input('budget') === '' ? null : $this->input('budget'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->sharedRules(),
            'piece' => ['required', 'string', Rule::in(array_keys(CommissionForm::PIECES))],
            'subject' => ['nullable', 'string', self::text(RequestText::SHORT_MAX)],
            'size' => ['nullable', 'string', Rule::in(array_keys(CommissionForm::SIZES))],
            'occasion' => ['nullable', 'string', self::text(RequestText::SHORT_MAX)],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before:'.now()->addYears(3)->toDateString()],
            'budget' => ['nullable', 'string', Rule::in(array_keys(CommissionForm::BUDGETS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'piece.required' => 'Please choose what kind of piece you have in mind. “Something else” is fine.',
            'piece.string' => 'Please choose what kind of piece you have in mind. “Something else” is fine.',
            'piece.in' => 'Please choose what kind of piece you have in mind. “Something else” is fine.',
            'size.in' => 'Please choose one of the sizes, or leave it out.',
            'budget.in' => 'Please choose one of the ranges, or leave it out.',
            'needed_by.date_format' => 'Please give the date as a day, month and year, or leave it out.',
            'needed_by.after_or_equal' => 'That date has passed. Please choose a later one, or leave it out.',
            'needed_by.before' => 'That date is a long way off. Please choose one within three years, or leave it out.',
        ];
    }

    /**
     * The guided answers in the words the visitor was shown.
     *
     * @return array<string, string>
     */
    public function answers(): array
    {
        $data = $this->validated();
        $text = fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return array_filter([
            'piece' => CommissionForm::PIECES[$data['piece']] ?? null,
            'subject' => $text('subject'),
            'size' => $text('size') !== null ? (CommissionForm::SIZES[$data['size']] ?? null) : null,
            'occasion' => $text('occasion'),
            'needed_by' => $text('needed_by'),
            'budget' => $text('budget') !== null ? (CommissionForm::BUDGETS[$data['budget']] ?? null) : null,
        ], fn (?string $value): bool => $value !== null);
    }

    protected function getRedirectUrl(): string
    {
        return CommissionController::address(ContactController::preview($this));
    }
}
