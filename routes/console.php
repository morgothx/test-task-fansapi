<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// withoutOverlapping(5): the default lock lasts 24 h, so a scheduler killed mid-run would block the check for a day.
Schedule::command('profiles:dispatch-due')->everyMinute()->withoutOverlapping(5)->onOneServer();
