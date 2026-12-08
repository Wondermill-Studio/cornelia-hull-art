<?php

use App\Models\Invitation;
use App\Models\SetUpLink;
use App\Models\TrustedDevice;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rows that are of no use any more, deleted daily: trusted devices whose 90
// days are over, set-up links that have expired, and invitations a week after
// their link expired (each model's prunable()).
Schedule::command('model:prune', ['--model' => [TrustedDevice::class, SetUpLink::class, Invitation::class]])->daily();

// Cache rows whose time is up (sign-in and email counts), which the database
// store deletes only when the same key is read again.
Schedule::command('studio:prune-cache')->daily();

// The photo pipeline (work package 6, plan section 6). Each is safe to
// repeat and never deletes or changes a source photograph.
Schedule::command('photos:reconcile')->hourly()->withoutOverlapping();
Schedule::command('photos:verify')->weekly()->withoutOverlapping();
Schedule::command('photos:clean-temp')->daily()->withoutOverlapping();

// Payments (Phase 5 plan, section 6): what a request or a message from the
// payment gateway should have settled and did not. Each minute; a run that
// is still going is not joined by a second, though two at once would do no
// harm (App\Shop\Checkout\Reconcile). The lock is given up after ten
// minutes should a run die holding it.
Schedule::command('shop:reconcile')->everyMinute()->withoutOverlapping(10);

// Jobs the queue gave up are kept for a fortnight, for whoever looks into
// a failure, and then deleted: they are not a record of anything (an
// email that failed says so in its order's or request's history), and
// what a job carried should not be kept for ever.
Schedule::command('queue:prune-failed', ['--hours' => 336])->daily();
