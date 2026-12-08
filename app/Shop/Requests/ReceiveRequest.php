<?php

namespace App\Shop\Requests;

use App\Enums\RequestKind;
use App\Inquiries\ReceiveInquiry;
use App\Models\PieceRequest;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Notifications\Shop\Requests\NewRequest;
use App\Notifications\Shop\Requests\RequestReceived;
use App\Shop\MadeToOrder\SeriesOffer;
use Illuminate\Validation\ValidationException;

/**
 * Takes a request from one of the two public forms (plan section 9, step
 * 1): for a piece from a series that Cornelia agrees first, or for an
 * individual commission. Nothing is paid, held or promised by it.
 *
 * The same protections as a Contact message, and counted with them
 * (D-147; App\Inquiries\ReceiveInquiry::admit()): the form's stamp, so
 * many from one network address in an hour, so many in a day from
 * everyone. The hidden field and the checks of what was typed happen
 * before this (the controllers and their form requests).
 *
 * The request keeps **its own copy** of what was chosen, in the words the
 * visitor saw (`chosen`, `answers`): the series' title, the style's name,
 * the price of one at that moment, the lead time. A later change to the
 * series changes nothing in it; the links to the series' rows are only
 * for the studio to find its way back.
 *
 * Then two emails, each once and each within its allowance
 * (RequestEmails): the studio is told, and the requester is told that it
 * arrived. The request is stored and listed whether or not either goes.
 */
final class ReceiveRequest
{
    public function __construct(private readonly RequestEmails $emails) {}

    /**
     * @param  Series  $series  A public series that is made by request.
     * @param  SeriesStyle|null  $style  One of its offered styles, or none chosen.
     * @param  array{name: string, email: string, message: string|null}  $fields  Checked and tidied already.
     *
     * @throws ValidationException When the stamp or a limit refuses it.
     */
    public function forSeries(Series $series, ?SeriesStyle $style, int $quantity, array $fields, mixed $stamp, ?string $networkAddress): PieceRequest
    {
        ReceiveInquiry::admit($stamp, $networkAddress, 'request');

        return $this->store([
            'kind' => RequestKind::Series,
            'series_id' => $series->id,
            'series_style_id' => $style?->id,
            'quantity' => max(1, min(PieceRequest::MAX_QUANTITY, $quantity)),
            'chosen' => array_filter([
                'series' => trim($series->title),
                'style' => $style !== null ? trim($style->label) : null,
                'price_cents' => SeriesOffer::cents($series, $style),
                'lead_time' => trim((string) $series->lead_time) !== '' ? trim((string) $series->lead_time) : null,
            ], fn (mixed $value): bool => $value !== null),
            ...$fields,
        ]);
    }

    /**
     * @param  array<string, string>  $answers  The guided form's answers, each in the words the visitor was shown (CommissionForm).
     * @param  array{name: string, email: string, message: string}  $fields
     *
     * @throws ValidationException When the stamp or a limit refuses it.
     */
    public function forCommission(array $answers, array $fields, mixed $stamp, ?string $networkAddress): PieceRequest
    {
        ReceiveInquiry::admit($stamp, $networkAddress, 'request');

        return $this->store([
            'kind' => RequestKind::Commission,
            'answers' => $answers,
            ...$fields,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function store(array $values): PieceRequest
    {
        $request = PieceRequest::query()->create($values);

        $this->emails->tellTheStudio($request, new NewRequest($request));
        $this->emails->acknowledge($request, new RequestReceived($request));

        return $request;
    }
}
