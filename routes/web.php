<?php

use App\Http\Controllers\FirstAdminController;
use App\Http\Middleware\RequireAppliedRegister;
use App\Support\StartTiles;
use Illuminate\Support\Facades\Route;

// Reine Informationsseite mit Links (#112). Die Brücke hat sonst keine Oberfläche (E55): keine Sitzung, keine
// Cookies, keine Skripte – darum ohne die Middleware-Gruppe «web».
Route::get('/', fn () => response()
    ->view('start', [
        'url' => config('ident.home.url'),
        'label' => config('ident.home.label'),
        'tiles' => StartTiles::parse((string) config('ident.home.tiles')),
    ])
    ->header('Cache-Control', 'public, max-age=300'))
    ->withoutMiddleware('web');

// Bestätigung des ersten Organisations-Admins durch die Schule (#36, E54): ebenfalls ohne Sitzung und Cookies. Es gibt
// keine Anmeldung, die eine fremde Seite ausnützen könnte; Schlüssel und Code stehen im Formular. Eigene Begrenzung.
Route::prefix('bestaetigung')->withoutMiddleware('web')->middleware([RequireAppliedRegister::class, 'throttle:first-admin'])->group(function () {
    Route::get('/', [FirstAdminController::class, 'show'])->name('first-admin');
    Route::post('/', [FirstAdminController::class, 'redeem'])->name('first-admin.redeem');
    Route::post('entscheid', [FirstAdminController::class, 'decide'])->name('first-admin.decide');
});
