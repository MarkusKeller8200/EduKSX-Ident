<?php

use App\Access\AccessProposals;
use App\Access\TransitionClaims;
use App\Accounts\RegisterGuard;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Löschregister (#84): jede Minute anwenden, falls die Datenbank zurückgespielt wurde, sonst Wächterkennung wechseln.
// Alle übrigen Aufgaben ruhen, solange das Register nicht angewendet ist (M1).
Schedule::command('ident:deletion-register', ['tick'])->everyMinute()->name('ident-deletion-register-tick')->withoutOverlapping();
$applied = fn (): bool => app(RegisterGuard::class)->applied();

// Steckbriefe der angeschlossenen Module täglich auffrischen (#8, Plattform S5)
Schedule::command('ident:module', ['refresh'])->dailyAt('03:15')->when($applied)->name('ident-modules-refresh')->withoutOverlapping();

// Ausgangswarteschlange (#9): fällige Wiederholungen jede Minute, alte Ereignisse täglich löschen
Schedule::command('ident:events', ['deliver-due'])->everyMinute()->when($applied)->name('ident-events-deliver')->withoutOverlapping();
Schedule::command('ident:events', ['prune'])->dailyAt('03:30')->when($applied)->name('ident-events-prune');
// Endgültig gescheiterte Lösch- und Entzugsereignisse dem Betrieb melden (#88), vor dem Morgenbericht um 07:00
Schedule::command('ident:events', ['report'])->timezone('Europe/Zurich')->dailyAt('06:30')->when($applied)->name('ident-events-report');

// Konten ohne abgeschlossene Anmeldung nach der Frist löschen (#81, I13)
Schedule::command('ident:accounts', ['prune-unlinked'])->dailyAt('03:45')->when($applied)->name('ident-accounts-prune-unlinked')->withoutOverlapping();

// Servicekonten entfernter Instanzen nach der Frist löschen, alte Anträge verfallen lassen (#91); das Protokoll dazu löscht der Core (#243)
Schedule::command('ident:instance', ['prune-audit'])->dailyAt('03:50')->when($applied)->name('ident-instances-prune-audit')->withoutOverlapping();

// Sperrstand (#36, IA6): aufgehobene Sperren und Entzüge nach Ablauf aller Tokens aus dem Verlauf; beendete
// Zuweisungen nach der Frist löschen (Auflage A4)
Schedule::command('ident:assign', ['prune', '--operator=planer'])->everyFiveMinutes()->when($applied)->name('ident-assign-prune')->withoutOverlapping();

// Überprüfung zum Schuljahreswechsel (#36, E28, E48): ab 1. Juni erinnern, 30 Tage nach Schuljahresbeginn sperren
Schedule::command('ident:assign', ['review-run', '--operator=planer'])->timezone('Europe/Zurich')->dailyAt('04:05')->when($applied)->name('ident-assign-review')->withoutOverlapping()->onOneServer();

// Zuordnung je Schule (#36, T6): Ausgangsstand der Vorlage je Organisation festhalten, Entwürfe und alte Versionen nach Frist
Schedule::command('ident:access-config', ['maintain', '--operator=planer'])->dailyAt('03:35')->when($applied)->name('ident-access-config')->withoutOverlapping()->onOneServer();

// Im Modul vergebene Rollen (#183): Abläufe, Ende und Ruhen nachführen, Fristen
Schedule::command('ident:module-role', ['maintain', '--operator=planer'])->everyFiveMinutes()->when($applied)->name('ident-module-role')->withoutOverlapping()->onOneServer();

// Plattformrollen (#36, E41, E88): Anträge verfallen lassen, versäumte Überprüfungen sperren, offene Schritte melden
Schedule::command('ident:platform', ['maintain', '--operator=planer'])->timezone('Europe/Zurich')->dailyAt('06:20')->when($applied)->name('ident-platform')->withoutOverlapping()->onOneServer();

// Rechte der Dienste (#132): Anträge verfallen lassen, offene und bald endende melden
Schedule::command('ident:service', ['maintain', '--operator=planer'])->timezone('Europe/Zurich')->dailyAt('06:25')->when($applied)->name('ident-service')->withoutOverlapping()->onOneServer();

// Feste Organisation je Anwendung (#162): Anträge verfallen lassen, alte Einträge kürzen oder löschen
Schedule::command('ident:binding', ['maintain', '--operator=planer'])->timezone('Europe/Zurich')->dailyAt('06:27')->when($applied)->name('ident-binding')->withoutOverlapping()->onOneServer();

// Anwendungen des Anmeldedienstes und ohne Eintrag (#174): Anträge verfallen lassen, Zahlen nach Frist löschen, melden
Schedule::command('ident:login-client', ['maintain'])->timezone('Europe/Zurich')->dailyAt('06:28')->when($applied)->name('ident-login-client')->withoutOverlapping()->onOneServer();

// Erster Organisations-Admin (#36, E54): nicht bestätigte Anträge verfallen nach 14 Tagen
Schedule::command('ident:first-admin', ['maintain', '--operator=planer'])->hourly()->when($applied)->name('ident-first-admin')->withoutOverlapping()->onOneServer();

// Meldeaufträge an die Schule (#95, V1): Mindestbesetzung Halt prüfen, erledigte nach 30 Tagen löschen; Morgenbericht
Schedule::command('ident:notice', ['check'])->dailyAt('03:55')->when($applied)->name('ident-notices-check')->withoutOverlapping()->onOneServer();
Schedule::command('ident:notice', ['report'])->timezone('Europe/Zurich')->dailyAt('06:30')->when($applied)->name('ident-notices-report')->onOneServer();

// Passkey-Pflicht (#118, #130): Stand der Durchsetzung alle 15 Minuten lesen (PD4), abgelaufene Ausnahmen löschen, Morgenbericht
Schedule::command('ident:passkey', ['read', '--operator=planer'])->everyFifteenMinutes()->when($applied)->name('ident-passkey-read')->withoutOverlapping()->onOneServer();
Schedule::command('ident:passkey', ['expire', '--operator=planer'])->hourlyAt(20)->when($applied)->name('ident-passkey-expire')->withoutOverlapping()->onOneServer();
Schedule::command('ident:passkey', ['report', '--operator=planer'])->timezone('Europe/Zurich')->dailyAt('06:30')->when($applied)->name('ident-passkey-report')->onOneServer();

// Befristete Zugehörigkeiten (#260, ZK9): Abgelaufenes endet am festgelegten Tag, auf fünf Minuten genau
Schedule::command('ident:membership-terms', ['--operator=planer'])->everyFiveMinutes()->when($applied)->name('ident-membership-terms')->withoutOverlapping()->onOneServer();

// Einladungen aus dem Portal (#152, EL9): stündlich, damit Adressen abgelaufener Einladungen nicht liegen bleiben
Schedule::command('ident:invitation', ['maintain'])->hourlyAt(40)->when($applied)->name('ident-invitations')->withoutOverlapping()->onOneServer();

// Vorschläge aus Modulen (#159, UE7): verfallene Übergaben (10 Minuten), Vorschläge (30 Tage) und Merker (12 Monate)
Schedule::call(fn (AccessProposals $proposals) => $proposals->prune())->everyMinute()->when($applied)->name('ident-proposals-prune')->withoutOverlapping()->onOneServer();

// Übertritt (#37, IA13): verfallene Übergaben (10 Minuten) und Einlösecodes löschen
Schedule::call(fn (TransitionClaims $claims) => $claims->prune())->everyMinute()->when($applied)->name('ident-transition-prune')->withoutOverlapping()->onOneServer();
