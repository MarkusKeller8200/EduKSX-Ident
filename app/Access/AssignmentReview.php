<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Membership\MembershipTerms;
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
 *   erfasst oder kontrolliert entsperrt wurde oder begann ({@see RoleAssignments::review()}).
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
     * Täglicher Lauf über alle Organisationen; das Kürzel ist `planer` oder das der Betreiberperson.
     *
     * @return array{due: int, suspended: int, reported: int}
     */
    public function run(string $operator = self::OPERATOR): array
    {
        $now = Carbon::now()->toDateTimeImmutable();
        $cycle = self::cycle($now);
        $stage = $cycle->stage($now);
        $result = ['due' => 0, 'suspended' => 0, 'reported' => 0];
        $open = [];
        self::open()->select('id', 'organization_id')->chunkById(500, function ($rows) use ($cycle, $stage, $now, $operator, &$result, &$open): void {
            foreach ($rows as $row) {
                $organizationId = strtolower((string) $row->organization_id);
                // bis zu drei Versuche; gezählt wird erst nach dem Abschluss der Transaktion
                $outcome = DB::transaction(fn (): ?string => $this->check((string) $row->id, $organizationId, $cycle, $stage, $now, $operator), 3);
                if ($outcome !== null) {
                    $result[$outcome]++;
                }
                if ($outcome === 'due') {
                    $open[$organizationId] = ($open[$organizationId] ?? 0) + 1;
                }
            }
        });
        // befristete Zugehörigkeiten gehören zur selben Überprüfung (#260, ZK9)
        foreach (MembershipTerms::dueCounts() as $organizationId => $count) {
            $open[$organizationId] = ($open[$organizationId] ?? 0) + $count;
        }
        foreach ($open as $organizationId => $count) {
            $this->notices->reviewsDue((string) $organizationId, $count);
        }

        return $result;
    }

    /** @return 'due'|'suspended'|'reported'|null */
    private function check(string $id, string $organizationId, ReviewCycle $cycle, string $stage, DateTimeImmutable $now, string $operator): ?string
    {
        // die Zuweisung und alle genehmigenden Stellen der Organisation in EINER Abfrage nach ID sperren: dieselbe
        // Reihenfolge wie beim Ende einer Zugehörigkeit, sonst drohte eine gegenseitige Blockade
        $assignment = RoleAssignment::query()->where('organization_id', $organizationId)
            ->where(fn (Builder $q) => $q->whereKey($id)->when($stage !== ReviewCycle::DUE,
                fn (Builder $q) => $q->orWhereIn('function_role', ReviewCycle::APPROVING_ROLES)))
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->orderBy('id')->lockForUpdate()->get()->first(fn (RoleAssignment $a) => $a->id === $id);
        if ($assignment === null || $assignment->state !== RoleAssignment::ACTIVE || $assignment->valid_until !== null || self::confirmed($cycle, $assignment)) {
            return null;
        }
        if ($stage === ReviewCycle::DUE) {
            return 'due';
        }
        if ($this->assignments->lastAuthority($assignment)) {
            $escalated = $stage === ReviewCycle::ESCALATED;
            if ($assignment->review_reported_at !== null && $assignment->review_reported_at >= ($escalated ? $cycle->graceEnd : $cycle->deadline)) {
                return null;
            }
            $assignment->forceFill(['review_reported_at' => $now])->save();
            $this->notices->forAssignment($assignment, $escalated ? 'review_escalated' : 'review_overdue');
            OperatorLog::record($operator, $escalated ? 'assignment.review_escalated' : 'assignment.review_overdue', $organizationId, ['assignment_id' => $id]);

            return 'reported';
        }
        $this->assignments->suspend($assignment, self::ORDER, $operator);
        OperatorLog::record($operator, 'assignment.review_suspended', $organizationId, ['assignment_id' => $id]);

        return 'suspended';
    }

    /**
     * Jetzt wirksam und ohne Enddatum; ein Beginn in der Zukunft ist noch nicht zu überprüfen.
     *
     * @return Builder<RoleAssignment>
     */
    private static function open(): Builder
    {
        return RoleAssignment::query()->where('state', RoleAssignment::ACTIVE)->whereNull('valid_until')->where('valid_from', '<=', Carbon::now());
    }

    private static function confirmed(ReviewCycle $cycle, RoleAssignment $assignment): bool
    {
        return $cycle->confirmed($assignment->reviewed_at?->toDateTimeImmutable(), $assignment->decided_at?->toDateTimeImmutable(),
            $assignment->created_at?->toDateTimeImmutable(), $assignment->valid_from->toDateTimeImmutable());
    }
}
