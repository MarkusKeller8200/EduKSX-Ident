<?php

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
