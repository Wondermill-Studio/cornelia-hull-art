<?php

namespace App\Enums;

/**
 * Where a refund stands, as the gateway states it. Only a refund that
 * succeeded counts toward what an order has had refunded.
 */
enum RefundState: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'On its way',
            self::Succeeded => 'Refunded',
            self::Failed => 'Did not go through',
            self::Cancelled => 'Cancelled',
        };
    }
}
