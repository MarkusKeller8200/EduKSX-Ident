<?php

/**
 * Bewertet einen ZAP-Bericht (#245): nicht bestanden bei Befunden ab «mittel» ohne begründete Ausnahme.
 *
 * Gibt nur das Ergebnis aus, nie einen Befund, eine Regel oder eine Anzahl: Protokoll und Zusammenfassung sind öffentlich.
 * Einzelheiten zeigt nur `--einzelheiten`, für den Lauf auf dem eigenen Rechner (docs/BETRIEB.md §17b).
 *
 * Aufruf: php .zap/bewerten.php bericht.json regeln.tsv https://<name>-test.eduksx.ch [--einzelheiten]
 */
[$report, $rules, $target] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
$details = ($argv[4] ?? null) === '--einzelheiten' && getenv('CI') === false;

$end = function (string $line, int $code): never {
    echo "ZAP-Lauf: {$line}\n";
    exit($code);
};

$exceptions = [];
foreach (is_file($rules) ? (file($rules, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
    if (str_starts_with($line, '#')) {
        continue;
    }
    $parts = explode("\t", $line);
    if (count($parts) !== 3 || ! ctype_digit($parts[0]) || $parts[1] !== 'IGNORE' || mb_strlen(trim($parts[2])) < 10) {
        $end('nicht bewertet, eine Ausnahme in .zap/regeln.tsv ist unvollständig oder nicht begründet.', 1);
    }
    $exceptions[$parts[0]] = true;
}

$data = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
$sites = is_array($data) && is_array($data['site'] ?? null) ? $data['site'] : [];
if (! in_array($target, array_column($sites, '@name'), true)) {
    $end('nicht bewertet, der Bericht ist leer oder gehört zu einer anderen Adresse.', 1);   // nie «bestanden» ohne geprüfte Seite
}

$failed = false;
foreach ($sites as $site) {
    foreach ($site['alerts'] ?? [] as $alert) {
        // ohne lesbare Stufe gilt der Befund als schwer
        $risk = ctype_digit((string) ($alert['riskcode'] ?? '')) ? (int) $alert['riskcode'] : 3;
        $open = $risk >= 2 && ! isset($exceptions[(string) ($alert['pluginid'] ?? '')]);
        $failed = $failed || $open;
        if ($details) {
            echo ($open ? 'OFFEN' : 'ok'), "\t{$risk}\t", $alert['pluginid'] ?? '?', "\t", $alert['name'] ?? '', "\n";
        }
    }
}
$failed ? $end('nicht bestanden. Einzelheiten stehen nie hier, siehe docs/BETRIEB.md §17b.', 1) : $end('bestanden.', 0);
