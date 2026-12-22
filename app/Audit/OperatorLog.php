<?php

namespace App\Audit;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;

/**
 * Betreiberbefehle nachvollziehbar (#77): jede Änderung über einen Befehl (Zugehörigkeiten, Rollen, Organisationen,
 * Module, erneutes Zustellen) als Eintrag im Sicherheitsprotokoll von eduksx/core (hash-verkettet, 1 Jahr) mit dem
 * Kürzel der Betreiberperson. Angaben nur als IDs und Schlüssel, nie Signaturschlüssel oder Inhalte.
 */
final class OperatorLog
{
    public const PATTERN = '/^[A-Za-z0-9._-]{2,40}$/';

    /** Kürzel der bestätigenden Stelle einer Schule (#36, E54); keine Betreiberperson darf es verwenden. */
    public const CONFIRMING = 'bestaetigende-stelle';

    /** Dieselbe Betreiberperson? Gross- und Kleinschreibung unterscheidet keine Personen. */
    public static function same(string $operator, ?string $other): bool
    {
        return $other !== null && strcasecmp($operator, $other) === 0;
    }

    /** @param  array<string, mixed>  $details */
    public static function record(string $operator, string $action, ?string $organizationId = null, array $details = []): void
    {
        $school = $operator === self::CONFIRMING;
        SecurityLog::record("ident.{$action}", $organizationId, $details, $school ? 'Bestätigende Stelle der Schule' : "Betreiber {$operator}",
            new Actor($school ? 'guest' : 'operator'));
    }
}
