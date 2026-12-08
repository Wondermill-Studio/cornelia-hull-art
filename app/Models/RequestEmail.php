<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One email about a request or its quote that the site set out to send
 * (App\Shop\Requests\RequestEmails): which kind, to the requester or to
 * the studio, and what became of it. `marker` is unique, which is what
 * makes each email go out once however often it is asked for. No address
 * and no name is kept here.
 *
 * @property int $id
 * @property int $request_id
 * @property string $kind
 * @property string $recipient "requester" or "studio".
 * @property string $marker
 * @property string $outcome
 * @property Carbon $created_at
 */
class RequestEmail extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
