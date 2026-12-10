<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    Artisan::call('ruangan:update-status');
})
    ->name('ruangan:update-status')
    ->everyMinute();

Schedule::call(function () {
    Artisan::call('penugasan:kirim-reminder');
})
    ->name('penugasan:kirim-reminder')
    ->everyMinute()
    ->withoutOverlapping();