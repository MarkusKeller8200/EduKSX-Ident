<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Steckbriefe der angeschlossenen Module täglich auffrischen (#8, Plattform S5)
Schedule::command('ident:module', ['refresh'])->dailyAt('03:15')->name('ident-modules-refresh')->withoutOverlapping();
