<?php

namespace App\Support;

/**
 * Liest die Kacheln der Startseite aus der Konfiguration (#112). Nur https-Adressen und nur freigegebene Icons;
 * fehlerhafte Einträge werden still weggelassen, damit die Seite immer erscheint.
 */
final class StartTiles
{
    public const ICONS = ['eduksx', 'glossary', 'registry'];

    /** @return list<array{icon: string, title: string, url: string}> */
    public static function parse(string $raw): array
    {
        $tiles = [];
        foreach (explode(';', $raw) as $entry) {
            $parts = array_map('trim', explode('|', $entry));
            if (count($parts) !== 3) {
                continue;
            }
            [$icon, $title, $url] = $parts;
            if (! in_array($icon, self::ICONS, true) || $title === '' || ! str_starts_with($url, 'https://')
                || filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $tiles[] = ['icon' => $icon, 'title' => $title, 'url' => $url];
        }

        return $tiles;
    }
}
