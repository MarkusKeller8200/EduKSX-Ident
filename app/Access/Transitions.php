<?php

namespace App\Access;

use App\Models\RoleAssignment;
use App\Models\Transition;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stand der Übertritte (#37; Architektur KONZEPT-IDENT §3d UT1–UT3, UT7, UT8, UT11, Vertrag IA11). Die Registry führt den
 * Übertritt, Ident übernimmt nur den gemeldeten Stand und hält die Zuweisungen daran:
 *
 * - Übernommen wird nur eine höhere Nummer; dieselbe Meldung ändert nichts, alles andere ist ein Widerspruch.
 * - «Abgeschlossen» ist endgültig und beendet sofort alle Zuweisungen des Übertritts, auch gesperrte und Anträge.
 * - Fällt eine abgebende Schulgemeinde, Klasse oder ein Einzelfall weg, enden ihre Zuweisungen sofort.
 * - Eine Zuweisung im Übertritt entsteht nur zu einem offenen, gemeldeten Übertritt derselben Organisation, mit
 *   gemeldeten Kennungen und einem Ende spätestens am 31. Juli vor dem Schuljahr der Aufnahme.
 */
final class Transitions
{
    /** Geltungsbereiche, die nur innerhalb eines Übertritts gelten. */
    public const SCOPES = ['transition', 'sending_organization', 'transition_class', 'transition_case'];

    public const AREA = 'transition';

    /** Rollen im Übertritt gelten nur in diesem Modul (UT12), und nur es meldet Übertritte (IA11). */
    public const MODULE = 'registry';

    /** Handelnde Stelle an Zuweisungen, die eine Meldung beendet. */
    public const OPERATOR = 'modul-registry';

    /** Höchste Aufbewahrung nach dem Abschluss in Monaten (UT11; Dauer ZU PRÜFEN, Architektur #22). */
    public const RETENTION_MONTHS = 12;

    /** So viele Jahre nach dem laufenden Kalenderjahr darf das Schuljahr der Aufnahme beim Eröffnen höchstens beginnen (UT15). */
    private const YEARS_AHEAD = 2;

    /**
     * Meldung übernehmen. `null`: Die Kennung gehört zu einer anderen Organisation.
     *
     * @param  array{transition_id: string, organization_id: string, school_year: int, state: string, sequence: int, sending_organizations: list<string>, classes: list<string>, single_cases: list<string>}  $report  geprüft nach `spec/v2/transition-report`
     * @return array{transition: Transition|null, outcome: 'accepted'|'unchanged'|'conflict'|'school_year'|'school_year_out_of_range', ended: int}|null
     */
    public function report(array $report, RoleAssignments $assignments): ?array
    {
        $content = ['school_year' => $report['school_year'], 'state' => $report['state'], 'sequence' => $report['sequence']];
        foreach (['sending_organizations', 'classes', 'single_cases'] as $list) {
            sort($report[$list]);   // die Reihenfolge trägt keine Bedeutung
            $content[$list] = $report[$list];
        }

        return DB::transaction(function () use ($report, $content, $assignments): ?array {
            $now = Carbon::now();
            // nur die erste Meldung zu einer Kennung: ein bestehender Übertritt lässt sich auch später noch ändern und abschliessen (UT15)
            if (! self::opens($report['school_year'], $now) && ! Transition::query()->whereKey($report['transition_id'])->exists()) {
                return ['transition' => null, 'outcome' => 'school_year_out_of_range', 'ended' => 0];
            }
            // zwei erste Meldungen zugleich: eine legt an, die andere wartet und wird danach verglichen
            $new = DB::table('transitions')->insertOrIgnore([
                ...$content, ...array_map(json_encode(...), array_filter($content, is_array(...))),
                'id' => $report['transition_id'], 'organization_id' => $report['organization_id'],
                'closed_at' => $report['state'] === Transition::CLOSED ? $now : null, 'created_at' => $now, 'updated_at' => $now,
            ]) === 1;
            $transition = Transition::query()->whereKey($report['transition_id'])->lockForUpdate()->firstOrFail();
            if (strtolower($transition->organization_id) !== $report['organization_id']) {
                return null;
            }
            if (! $new) {
                $outcome = $this->compare($transition, $content);
                if ($outcome !== 'accepted') {
                    return ['transition' => $transition, 'outcome' => $outcome, 'ended' => 0];
                }
                $transition->forceFill([...$content, 'closed_at' => $report['state'] === Transition::CLOSED ? $now : null])->save();
            }

            if ($transition->state === Transition::CLOSED) {
                TransitionClaims::close($transition);
            }

            return ['transition' => $transition, 'outcome' => 'accepted', 'ended' => $this->endStale($transition, $assignments)];
        }, 3);   // eine Verklemmung mit einer gleichzeitigen Vergabe löst die Wiederholung
    }

    /** Darf ein Übertritt in dieses Schuljahr jetzt eröffnet werden (UT15)? Massgebend ist das Datum in der Schweiz. */
    private static function opens(int $schoolYear, Carbon $now): bool
    {
        return $schoolYear <= $now->copy()->setTimezone('Europe/Zurich')->year + self::YEARS_AHEAD && Transition::latestEndOf($schoolYear) > $now;
    }

    /** Gehört die Rolle des Katalogs zum Übertritt? Eine eigene Rolle vorher auf ihre Grundrolle zurückführen. */
    public static function isRole(string $baseRole): bool
    {
        return explode('.', $baseRole)[0] === self::AREA;
    }

    public function find(string $id, string $organizationId): ?Transition
    {
        return Transition::query()->whereKey($id)->where('organization_id', $organizationId)->first();
    }

    /**
     * Spätestes Ende nach UT8, solange der Übertritt offen ist; sonst null.
     *
     * @param  array<string, string>  $scopes
     */
    public function openUntil(string $organizationId, array $scopes): ?DateTimeImmutable
    {
        $transition = Str::isUuid($scopes['transition'] ?? '') ? Transition::query()->whereKey($scopes['transition'])
            ->where('organization_id', strtolower($organizationId))->where('state', Transition::OPEN)->sharedLock()->first() : null;

        return $transition?->latestEnd();
    }

    /**
     * Darf es diese Zuweisung geben? Innerhalb der Transaktion der Vergabe aufrufen: Die Zeile bleibt bis zu ihrem Ende
     * gesperrt, ein gleichzeitiger Abschluss wartet und beendet die neue Zuweisung dann mit. Meldungen nennen nie Kennungen (UT7).
     *
     * @param  array<string, string>  $scopes
     * @return list<string>
     */
    public function problems(string $organizationId, string $baseRole, array $scopes, ?DateTimeImmutable $until): array
    {
        if (! self::isRole($baseRole)) {
            return array_intersect(self::SCOPES, array_keys($scopes)) === [] ? []
                : ['Geltungsbereiche des Übertritts gelten nur für Rollen im Übertritt.'];
        }
        if (array_diff(array_keys($scopes), self::SCOPES) !== [] || ! isset($scopes['transition'])) {
            return ['Eine Rolle im Übertritt nennt den Übertritt und nur Geltungsbereiche des Übertritts (UT5).'];
        }
        // genau die gemeldete Schreibweise: Mit einer anderen fände der Abschluss die Zuweisung nicht
        $transition = Str::isUuid($scopes['transition']) ? Transition::query()->whereKey($scopes['transition'])
            ->where('organization_id', strtolower($organizationId))->sharedLock()->first() : null;
        if ($transition === null || $transition->id !== $scopes['transition'] || $transition->state !== Transition::OPEN) {
            return ['Diesen Übertritt hat die Registry der Schule nicht gemeldet, oder er ist abgeschlossen (UT3).'];
        }
        $problems = $this->covers($transition, $scopes) ? [] : ['Abgebende Schulgemeinde oder Klasse gehört nicht zum gemeldeten Stand dieses Übertritts (UT3).'];
        if ($until === null || $until > $transition->latestEnd()) {
            $problems[] = "Zuweisungen in diesem Übertritt enden spätestens am 31. Juli {$transition->school_year} (UT8).";
        }

        return $problems;
    }

    /**
     * Stand löschen (UT11): 12 Monate nach dem Abschluss, spätestens aber 12 Monate nach dem 31. Juli, an dem jede Zuweisung
     * endet, auch wenn der Abschluss nie gemeldet wurde. Früher, sobald dieser Tag vorbei ist und es keine Zuweisung mehr gibt.
     * Nie vorher: Sonst liesse sich ein abgeschlossener Übertritt mit einer alten Meldung wieder eröffnen.
     */
    public function purge(?Carbon $now = null): int
    {
        $at = ($now ?? Carbon::now())->toImmutable();
        $deleted = 0;
        foreach (Transition::query()->where('school_year', '<=', $at->year)->lazyById(200) as $transition) {
            $end = $transition->latestEnd();
            if ($end > $at) {
                continue;
            }
            $from = $transition->closed_at !== null && $transition->closed_at < $end ? $transition->closed_at->toImmutable() : $end;
            if ($from->addMonthsNoOverflow(self::RETENTION_MONTHS) <= $at || ! $this->assignments($transition)->exists()) {
                $transition->delete();
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return 'accepted'|'unchanged'|'conflict'|'school_year'
     */
    private function compare(Transition $transition, array $content): string
    {
        if ($content['sequence'] <= $transition->sequence || $transition->state === Transition::CLOSED) {
            return $content === $transition->only(array_keys($content)) ? 'unchanged' : 'conflict';
        }

        return $content['school_year'] === $transition->school_year ? 'accepted' : 'school_year';
    }

    /** Zuweisungen beenden, die der übernommene Stand nicht mehr trägt (UT3, UT8). */
    private function endStale(Transition $transition, RoleAssignments $assignments): int
    {
        $ended = 0;
        $open = $this->assignments($transition)->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($open as $assignment) {
            // auch ein zu spätes Ende aus der Zeit vor der ersten Meldung (UT8)
            $inTime = $assignment->valid_until !== null && $assignment->valid_until <= $transition->latestEnd();
            // aus einer Übergabe steht die abgebende Schulgemeinde neben den Geltungsbereichen (UT14)
            $known = $assignment->transition_sending_id === null || in_array($assignment->transition_sending_id, $transition->sending_organizations, true);
            if ($transition->state === Transition::OPEN && $inTime && $known && $this->covers($transition, $assignment->scopes)) {
                continue;
            }
            $assignments->endOne($assignment, $transition->state === Transition::OPEN ? 'transition-change' : 'transition-closed', self::OPERATOR);
            $ended++;
        }

        return $ended;
    }

    /** @return Builder<RoleAssignment> */
    private function assignments(Transition $transition): Builder
    {
        return RoleAssignment::query()->where('organization_id', $transition->organization_id)->where('scopes->transition', $transition->id);
    }

    /** @param  array<string, string>  $scopes */
    private function covers(Transition $transition, array $scopes): bool
    {
        foreach ($transition->references() as $type => $known) {
            if (isset($scopes[$type]) && ! in_array($scopes[$type], $known, true)) {
                return false;
            }
        }

        return true;
    }
}
