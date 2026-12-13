<?php

namespace App\Http\Requests\Site;

use App\Http\Controllers\Site\ContactController;
use App\Http\Controllers\Site\SeriesRequestController;
use App\Models\PieceRequest;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Shop\Requests\RequestText;
use App\Site\PublicCatalog;
use App\Site\PublicPresenter;
use Closure;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A request for a piece from a series that Cornelia agrees first: the
 * style (named as the series' page names it, never by a record's number),
 * how many, and what the visitor would like her to know. No price is
 * sent or read: nothing is priced until Cornelia writes a quote.
 */
class SendSeriesRequest extends SendRequestForm
{
    private ?Series $found = null;

    protected function mustExist(): void
    {
        $this->series();
    }

    /** The series asked about: public, and made by request. Anything else is "not found". */
    public function series(): Series
    {
        return $this->found ??= SeriesRequestController::seriesFor((string) $this->route('slug'), app(PublicCatalog::class))
            ?? throw new NotFoundHttpException;
    }

    /** The style chosen, or null for none. */
    public function style(): ?SeriesStyle
    {
        return app(PublicPresenter::class)->styleByKey($this->series(), $this->input('style'));
    }

    protected function messageMax(): int
    {
        return RequestText::SERIES_MESSAGE_MAX;
    }

    protected function messageRequired(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->sharedRules(),
            'style' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== '' && $this->style() === null) {
                    $fail('That style is no longer offered. Please choose again.');
                }
            }],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.PieceRequest::MAX_QUANTITY],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $many = 'Each one is made by hand, so please ask for between 1 and '.PieceRequest::MAX_QUANTITY.'. For more, tell Cornelia in your note.';

        return [
            ...parent::messages(),
            'style.string' => 'That style is no longer offered. Please choose again.',
            'style.max' => 'That style is no longer offered. Please choose again.',
            'quantity.required' => $many,
            'quantity.integer' => $many,
            'quantity.min' => $many,
            'quantity.max' => $many,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return SeriesRequestController::address((string) $this->route('slug'), is_string($this->input('style')) ? $this->input('style') : null, ContactController::preview($this));
    }
}
