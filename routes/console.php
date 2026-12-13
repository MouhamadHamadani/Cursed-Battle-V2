<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('game:regen-tick')->everyFiveMinutes();

// ADR-006 §6: the approved second scheduled job. Bots out of hospital go back to full HP.
// The overlap lock expires after 10 minutes, not the 1440 default: a killed run must not
// stop bot healing for a day.
Schedule::command('game:restore-bots')->everyFiveMinutes()->withoutOverlapping(10);
