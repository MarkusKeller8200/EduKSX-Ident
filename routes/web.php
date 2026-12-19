<?php

use Illuminate\Support\Facades\Route;

// Die Brücke hat keine Oberfläche (E55). Wer die Adresse im Browser aufruft, landet bei der Anmeldung bzw. Konsole
// von Zitadel statt auf einer Framework-Seite (#110).
Route::get('/', fn () => redirect()->away(rtrim((string) config('ident.issuer'), '/').'/ui/console'));
