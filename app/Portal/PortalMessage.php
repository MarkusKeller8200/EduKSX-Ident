<?php

namespace App\Portal;

/**
 * Meldungen der Dienste für die Oberfläche (UI-Richtlinie: keine Entscheid- und Issue-Nummern in Texten). Die Dienste
 * nennen in Klammern die Regel aus dem Konzept oder die Option des Befehls; im Portal hilft das niemandem.
 */
final class PortalMessage
{
    public static function clean(string $message): string
    {
        $message = preg_replace('/\s*\((?:[^()]*\b(?:[A-Z]{1,3}\d+[a-z]?|#\d+|§\s?\d+|--[a-z-]+|withdraw|resume|issue-key|EDUKSX_[A-Z_]+)\b[^()]*)\)/u', '', $message) ?? $message;

        return trim(preg_replace('/\s{2,}/', ' ', $message) ?? $message);
    }
}
