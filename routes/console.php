<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Protected payments expire when their 24-hour funding window closes. Without
// this, an unpaid agreement would sit open forever and block the buyer's limit.
Schedule::command('airlipa:expire-protected-payments')
    ->everyMinute()
    ->withoutOverlapping();
