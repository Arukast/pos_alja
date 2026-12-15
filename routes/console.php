<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('backup:tick')->everyMinute()->withoutOverlapping(5);
Schedule::command('backup:reap-stale')->everyFifteenMinutes()->withoutOverlapping(5);
