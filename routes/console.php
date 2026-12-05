<?php

use App\Models\TrustedDevice;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Trusted devices whose 90 days are over are of no use: delete their rows
// (App\Models\TrustedDevice::prunable).
Schedule::command('model:prune', ['--model' => [TrustedDevice::class]])->daily();
