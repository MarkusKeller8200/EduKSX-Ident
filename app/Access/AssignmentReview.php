<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\ReviewCycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Überprüfung der Zuweisungen zum Schuljahreswechsel (#36 T7; Rollenkonzept R9, E28, E37, E48). Fristen aus dem
 * Baustein des Core ({@see ReviewCycle}), damit Ident und der lokale Betrieb gleich entscheiden (R44):
 *
 * - Überprüft werden wirksame Zuweisungen ohne Enddatum. Bestätigt ist, was seit dem 1. Juni bestätigt, genehmigt,
 *   erfasst oder kontrolliert entsperrt wurde ({@see RoleAssignments::review()}).
 * - Ab 1. Juni entsteht je Organisation ein Meldeauftrag mit der Anzahl offener Bestätigungen (höchstens alle 30 Tage).
 * - 30 Tage nach Schuljahresbeginn sperrt der tägliche Lauf, was nicht bestätigt ist; gelöscht wird nichts.
 * - Der letzte Organisations-Admin und die letzte genehmigende Stelle werden nicht gesperrt, sondern gemeldet; nach
 *   30 weiteren Tagen folgt der zweite Auftrag für den Plattformbetrieb. Er handelt nur auf schriftlichen Auftrag der
 *   Schule (E25); die Zuweisung bleibt bis dahin wirksam.
 */
final class AssignmentReview
{
    /** Schuljahr und Fristen gelten in der Schweiz, nicht in der Zeitzone der Anwendung (UTC). */
    public const ZONE = 'Europe/Zurich';

    /** Kürzel im Protokoll und in der Zuweisung für Schritte des Planers. */
    public const OPERATOR = 'planer';

    public const ORDER = 'review-overdue';

    public function __construct(private readonly RoleAssignments $assignments, private readonly AccessNotices $notices) {}

    public static function cycle(?DateTimeImmutable $now = null): ReviewCycle
    {
        return ReviewCycle::at($now ?? Carbon::now()->toDateTimeImmutable(), new DateTimeZone(self::ZONE));
    }

    /**
     * Zuweisungen, die in diesem Durchgang noch zu bestätigen sind.
     *
     * @return list<RoleAssignment>
     */
    public function due(string $organizationId): array
    {
        $cycle = self::cycle();

        return array_values(self::open()->where('organization_id', strtolower($organizationId))->orderBy('id')->get()
            ->reject(fn (RoleAssignment $a) => self::confirmed($cycle, $a))->all());
    }

    /**
     * Täglicher Lauf über alle Organisationen.
     *
     * @return array{due: int, suspended: int, reported: int}
     */
    public function run(): array
    {
        $now = Carbon::now()->toDateTimeImmutable();
        $cycle = self::cycle($now);
        $stage = $cycle->stage($now);
        $result = ['due' => 0, 'suspended' => 0, 'reported' => 0];
        $open = [];
        self::open()->select('id')->chunkById(500, function ($rows) use ($cycle, $stage, $now, &$result, &$open): void {
            foreach ($rows as $row) {
                $this->check((string) $row->id, $cycle, $stage, $now, $result, $open);
            }
        });
        foreach ($open as $organizationId => $count) {
            $this->notices->reviewsDue((string) $organizationId, $count);
        }

        return $result;
    }

    /**
     * @param  array{due: int, suspended: int, reported: int}  $result
     * @param  array<string, int>  $open
     */
    private function check(string $id, ReviewCycle $cycle, string $stage, DateTimeImmutable $now, array &$result, array &$open): void
    {
        DB::transaction(function () use ($id, $cycle, $stage, $now, &$result, &$open): void {
            $organizationId = RoleAssignment::query()->whereKey($id)->value('organization_id');
            if ($stage !== ReviewCycle::DUE) {
                // alle Verwaltungs- und Genehmigungsstellen der Organisation in fester Reihenfolge sperren (zwei Instanzen, Entzug)
                RoleAssignment::query()->where('organization_id', $organizationId)->whereIn('function_role', ReviewCycle::APPROVING_ROLES)
                    ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->orderBy('id')->lockForUpdate()->get();
            }
            $assignment = self::open()->whereKey($id)->lockForUpdate()->first();
            if ($assignment === null || self::confirmed($cycle, $assignment)) {
                return;
            }
            $organizationId = strtolower((string) $assignment->organization_id);
            if ($stage === ReviewCycle::DUE) {
                $open[$organizationId] = ($open[$organizationId] ?? 0) + 1;
                $result['due']++;

                return;
            }
            if ($this->assignments->lastAuthority($assignment)) {
                $escalated = $stage === ReviewCycle::ESCALATED;
                if ($assignment->review_reported_at === null || $assignment->review_reported_at < ($escalated ? $cycle->graceEnd : $cycle->deadline)) {
                    $assignment->forceFill(['review_reported_at' => $now])->save();
                    $this->notices->forAssignment($assignment, $escalated ? 'review_escalated' : 'review_overdue');
                    OperatorLog::record(self::OPERATOR, $escalated ? 'assignment.review_escalated' : 'assignment.review_overdue', $organizationId, ['assignment_id' => $id]);
                    $result['reported']++;
                }

                return;
            }
            $this->assignments->suspend($assignment, self::ORDER, self::OPERATOR);
            OperatorLog::record(self::OPERATOR, 'assignment.review_suspended', $organizationId, ['assignment_id' => $id]);
            $result['suspended']++;
        });
    }

    /** @return Builder<RoleAssignment> */
    private static function open(): Builder
    {
        return RoleAssignment::query()->where('state', RoleAssignment::ACTIVE)->whereNull('valid_until');
    }

    private static function confirmed(ReviewCycle $cycle, RoleAssignment $assignment): bool
    {
        return $cycle->confirmed($assignment->reviewed_at?->toDateTimeImmutable(), $assignment->decided_at?->toDateTimeImmutable(),
            $assignment->created_at?->toDateTimeImmutable());
    }
}
