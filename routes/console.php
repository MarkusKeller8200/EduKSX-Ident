<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Steckbriefe der angeschlossenen Module täglich auffrischen (#8, Plattform S5)
Schedule::command('ident:module', ['refresh'])->dailyAt('03:15')->name('ident-modules-refresh')->withoutOverlapping();

// Ausgangswarteschlange (#9): fällige Wiederholungen jede Minute, alte Ereignisse täglich löschen
Schedule::command('ident:events', ['deliver-due'])->everyMinute()->name('ident-events-deliver')->withoutOverlapping();
Schedule::command('ident:events', ['prune'])->dailyAt('03:30')->name('ident-events-prune');

// Konten ohne abgeschlossene Anmeldung nach der Frist löschen (#81, I13)
Schedule::command('ident:accounts', ['prune-unlinked'])->dailyAt('03:45')->name('ident-accounts-prune-unlinked')->withoutOverlapping();
