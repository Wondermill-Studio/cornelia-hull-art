<?php

namespace App\Enums;

/**
 * What there is to tell about an order (App\Shop\Announcements). Each is
 * delivered as the event of the same name in App\Events\Shop.
 */
enum AnnouncementKind: string
{
    case Paid = 'paid';
    case NotCompleted = 'not_completed';
    case Refunded = 'refunded';
    case NeedsAttention = 'needs_attention';
}
