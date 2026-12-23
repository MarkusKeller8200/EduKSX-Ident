<?php

namespace App\Claims;

use App\Access\OrganizationAccess;
use App\Models\ConnectedModule;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Tag, seit dem eine Zuweisung ununterbrochen gilt (`valid_from` im Token, #168; Architektur KONZEPT-ROLLEN §8h MX22).
 * Das Modul prüft damit die Wartefrist der zweiten Person.
 *
 * - Es zählt der späteste von Gültigkeitsbeginn, Entscheid und letzter Entsperrung: Vorher gab die Zuweisung kein Recht.
 *   Eine Kontosperre zählt nicht: Die Zuweisung gilt weiter, und Fehlversuche Dritter sollen keine Freigaben aufhalten.
 * - Eine geänderte Zuordnung beginnt nicht neu, denn eine zweite Person hat sie bestätigt (R15). Nur wo niemand das tat,
 *   beim ersten Stand eines Moduls in einer Organisation, zählt frühestens dieser ({@see OrganizationAccess::mappedSince()}).
 * - Nur Datum (UTC), höchstens {@see MAX_DAYS} Tage zurück: Das Token verrät nicht, wie lange jemand eine Rolle schon hat.
 * - Nur für eingeschaltete Module: Ein Modul mit einem Core ohne dieses Feld weist das ganze Token ab.
 */
final class AssignmentStart
{
    public const KEY = 'valid_from';

    public const MAX_DAYS = 30;

    public static function enabledFor(ConnectedModule $module): bool
    {
        return in_array($module->module_key, (array) config('ident.valid_from_modules', []), true);
    }

    public static function day(RoleAssignment|PlatformAssignment $assignment, DateTimeImmutable $now, ?DateTimeImmutable $mappedSince = null): string
    {
        $starts = array_filter([$assignment->valid_from, $assignment->decided_at, $assignment->resumed_at, $mappedSince]);
        $latest = max(array_map(fn ($at): int => $at->getTimestamp(), $starts));
        $limit = CarbonImmutable::instance($now)->utc()->subDays(self::MAX_DAYS)->getTimestamp();

        return CarbonImmutable::createFromTimestampUTC(max($latest, $limit))->format('Y-m-d');
    }

    /**
     * Einträge ohne den Tag, für die Gegenprüfung mit dem Baustein des Core: Dessen Schema kennt das Feld bis 0.11 nicht.
     *
     * @param  array<string, list<array<string, mixed>>>  $modules
     * @return array<string, list<array<string, mixed>>>
     */
    public static function without(array $modules): array
    {
        return array_map(fn (array $entries): array => array_map(fn (array $entry): array => array_diff_key($entry, [self::KEY => true]), $entries), $modules);
    }
}
