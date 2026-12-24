<?php

/*
 * Aussehen der lokalen Anmeldeseite wie auf test (KONZEPT-IDENT I3, I10): Logo, Farben und Texte von EduKSX, der Name des
 * Anmeldedienstes erscheint nirgends, keine Selbstregistrierung (Konten entstehen über Edulog oder eine Einladung).
 * Farben aus @eduksx/ui (primary, background, destructive-foreground, foreground), Bilder aus @eduksx/ui 0.13.0 (icons/,
 * Logos seitlich auf den Inhalt beschnitten, sonst stehen sie nicht in der Mitte).
 * Erwartet `$zitadel` aus einrichten.php; läuft nach jeder Änderung an dieser Datei oder den Bildern einmal.
 */

$bilder = ['logo' => 'logo-hell.png', 'logo/dark' => 'logo-dunkel.png', 'icon' => 'icon-hell.png', 'icon/dark' => 'icon-dunkel.png'];
$stand = md5(implode('', array_map(md5_file(...), [__FILE__, ...array_map(fn (string $f): string => __DIR__."/bilder/{$f}", array_values($bilder))])));
if (is_file(ABLAGE.'gestaltung') && file_get_contents(ABLAGE.'gestaltung') === $stand) {
    return;
}

$label = [
    'primaryColor' => '#d97400', 'backgroundColor' => '#ffffff', 'warnColor' => '#b71c1c', 'fontColor' => '#222222',
    'primaryColorDark' => '#ff8a00', 'backgroundColorDark' => '#151b24', 'warnColorDark' => '#ff8a80', 'fontColorDark' => '#f2f5f8',
    'hideLoginNameSuffix' => true, 'disableWatermark' => true, 'themeMode' => 'THEME_MODE_AUTO',
];
$aktuell = $zitadel()->get('/admin/v1/policies/label')->json('policy');
if (array_diff_assoc($label, array_intersect_key($aktuell, $label)) !== []) {   // unverändert speichern weist Zitadel ab
    $zitadel()->put('/admin/v1/policies/label', $label);
}
foreach ($bilder as $ziel => $datei) {
    $zitadel()->attach('file', (string) file_get_contents(__DIR__."/bilder/{$datei}"), $datei, ['Content-Type' => 'image/png'])
        ->post("/assets/v1/instance/policy/label/{$ziel}");
}
$zitadel()->withBody('{}', 'application/json')->post('/admin/v1/policies/label/_activate');

$policy = $zitadel()->get('/admin/v1/policies/login')->json('policy');
if ($policy['allowRegister'] ?? false) {
    $zitadel()->put('/admin/v1/policies/login', ['allowRegister' => false] + array_diff_key($policy, array_flip(['details', 'isDefault', 'idps', 'secondFactors', 'multiFactors'])));
}

$titel = [
    'de' => ['title' => 'Anmelden bei EduKSX', 'description' => 'Melden Sie sich mit Ihrem EduKSX-Konto an.'],
    'en' => ['title' => 'Sign in to EduKSX', 'description' => 'Sign in with your EduKSX account.'],
];
foreach ($zitadel()->get('/admin/v1/languages')->json('languages') as $sprache) {
    $texte = $zitadel()->get('/v2/settings/hosted_login_translation', ['instance' => 'true', 'locale' => $sprache])->json('translations') ?? [];
    array_walk_recursive($texte, function (mixed &$text) use ($sprache): void {
        $text = is_string($text) ? str_ireplace('zitadel', 'EduKSX', $sprache === 'de' ? str_replace('ß', 'ss', $text) : $text) : $text;
    });
    // immer alle Texte: Speichern ersetzt die bisherigen
    $zitadel()->put('/v2/settings/hosted_login_translation', ['instance' => true, 'locale' => $sprache,
        'translations' => array_replace_recursive($texte, isset($titel[$sprache]) ? ['loginname' => $titel[$sprache]] : [])]);
}

file_put_contents(ABLAGE.'gestaltung', $stand);
echo "[lokal] Gestaltung der Anmeldeseite gesetzt.\n";
