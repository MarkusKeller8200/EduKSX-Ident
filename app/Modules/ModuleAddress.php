<?php

namespace App\Modules;

use EduKSX\Core\Fetch\FetchRefused;
use EduKSX\Core\Fetch\SafeFetch;

/**
 * Adresse eines Moduls prüfen (#8, #266). Die Regeln stehen allein im Core ({@see SafeFetch}, Einstellungen unter
 * `eduksx.fetch`); hier wird nur seine Ablehnung zu jener des Modulverzeichnisses.
 */
final class ModuleAddress
{
    /**
     * @return array<string, mixed> Optionen für genau einen HTTP-Aufruf an diese Adresse, gebunden an die geprüfte IP-Adresse
     *
     * @throws ModuleRejected
     */
    public static function options(string $url): array
    {
        try {
            return SafeFetch::options($url);
        } catch (FetchRefused $e) {
            throw new ModuleRejected($e->getMessage());
        }
    }
}
