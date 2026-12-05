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
