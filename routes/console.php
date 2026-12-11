<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('queue:auto-no-show')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('appointments:mark-noshow')
    ->dailyAt('00:10')
    ->withoutOverlapping()
    ->onOneServer();
