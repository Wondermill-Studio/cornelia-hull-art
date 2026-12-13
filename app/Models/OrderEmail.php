<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One email about an order that the site set out to send
 * (App\Shop\Orders\OrderEmails): which kind, to the buyer or to the
 * studio, and what became of it. `marker` is unique, which is what makes
 * each email go out once however often it is asked for. No address and no
 * name is kept here.
 *
 * @property int $id
 * @property int $order_id
 * @property string $kind
 * @property string $recipient "buyer" or "studio".
 * @property string $marker
 * @property string $outcome
 * @property Carbon $created_at
 */
class OrderEmail extends Model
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
