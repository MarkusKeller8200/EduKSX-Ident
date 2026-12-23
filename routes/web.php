<?php

use App\Http\Controllers\FirstAdminController;
use App\Http\Controllers\ModuleRoleController;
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

// Schritte an Rollen eines Moduls bestätigen (#183, KONZEPT-ROLLEN §8m VM7): Anmeldung mit Passkey, ein Cookie nur für diese
// Seite und höchstens 10 Minuten, sonst nichts im Browser. Der Rücksprung der Anmeldung ist fest im Anmeldedienst hinterlegt.
Route::prefix('rollen')->withoutMiddleware('web')->middleware([RequireAppliedRegister::class, 'throttle:module-role'])->group(function () {
    Route::get('anmeldung', [ModuleRoleController::class, 'callback'])->name('module-role.callback');
    Route::get('{step}', [ModuleRoleController::class, 'show'])->whereUuid('step')->name('module-role');
    Route::post('{step}', [ModuleRoleController::class, 'decide'])->whereUuid('step')->name('module-role.decide');
});
