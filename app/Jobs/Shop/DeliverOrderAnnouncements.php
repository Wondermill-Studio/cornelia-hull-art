<?php

namespace App\Jobs\Shop;

use App\Shop\Announcements;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delivers whatever is waiting to be told about orders
 * (App\Shop\Announcements). It names no order: it takes up every row that
 * is due, so running it twice, or late, or not at all (the reconciliation
 * run does the same work each minute) changes nothing.
 */
final class DeliverOrderAnnouncements implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Announcements::deliverPending();
    }
}
