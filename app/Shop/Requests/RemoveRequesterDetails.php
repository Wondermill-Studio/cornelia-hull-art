<?php

namespace App\Shop\Requests;

use App\Enums\ActivityAction;
use App\Models\PieceRequest;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Blanks a request's requester details and keeps the request: her name
 * and her email address become empty, and the request says when that was
 * done. What she asked for, the quotes, their states and the history all
 * stay, and so does the order a quote was paid with, which keeps its own
 * buyer's details and has its own service
 * (App\Shop\Orders\RemoveBuyerDetails).
 *
 * Groundwork only, like that service. How long such details are kept is
 * not decided (D-168): nothing calls this by itself, and no screen offers
 * it. Whatever is decided, this is the one place that removes them.
 *
 * One conditional UPDATE: done twice, it happens once. Afterwards no
 * email can be addressed to the request
 * (PieceRequest::routeNotificationForMail()), and a quote that is still
 * open is paid without an email address given beforehand.
 *
 * Not touched: what she wrote in the request (her description, her
 * answers), which is what was asked for and may itself say who she is;
 * Cornelia's private notes; and the page at the request's own address,
 * which goes on showing where the request stands.
 *
 * The columns are NOT NULL, so "empty" is the empty string.
 */
final class RemoveRequesterDetails
{
    /**
     * @return bool Whether this call removed them.
     */
    public function from(PieceRequest $request, ?User $by = null): bool
    {
        return DB::transaction(function () use ($request, $by): bool {
            $values = [
                ...array_fill_keys(PieceRequest::REQUESTER_DETAILS, ''),
                'requester_details_removed_at' => now(),
                'updated_at' => now(),
            ];

            $removed = PieceRequest::query()->whereKey($request->id)->whereNull('requester_details_removed_at')
                ->toBase()->update($values) === 1;

            if ($removed) {
                $request->forceFill($values)->syncOriginalAttributes(array_keys($values));
                ActivityRecorder::record(ActivityAction::RequesterDetailsRemoved, $request, $request->inWords(), $by);
            }

            return $removed;
        });
    }
}
