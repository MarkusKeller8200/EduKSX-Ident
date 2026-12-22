<?php

namespace Tests\Feature;

use App\Access\AccessNotices;
use App\Access\AssignmentReview;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\Membership;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Überprüfung zum Schuljahreswechsel (#36 T7; Rollenkonzept R9, E28, E37, E48). Nur erfundene Daten. */
final class AssignmentReviewTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Zuweisung aus dem Vorjahr. */
    private function old(Account $account, string $role, Account $by, ?DateTimeImmutable $until = null): RoleAssignment
    {
        $assignment = $this->grant($account, $role, $by, null, null, $until);
        DB::table('role_assignments')->where('id', $assignment->id)->update(['created_at' => '2026-09-01 08:00:00',
            'valid_from' => '2026-09-01 08:00:00', 'decided_at' => $assignment->decided_at === null ? null : '2026-09-01 08:00:00']);

        return $assignment->refresh();
    }

    /** @return array{due: int, suspended: int, reported: int} */
    private function runAt(string $time): array
    {
        Carbon::setTestNow($time);

        return app(AssignmentReview::class)->run();
    }

    /** @return list<string> */
    private function notices(): array
    {
        return array_map(strval(...), DB::table('access_notices')->where('kind', 'like', 'review_%')->orderBy('created_at')->orderBy('id')->pluck('kind')->all());
    }

    public function test_reminder_from_june_then_suspension_after_thirty_days_of_the_school_year(): void
    {
        $by = $this->person('400', $this->schuleA);
        $teacher = $this->person('401', $this->schuleA);
        $other = $this->person('402', $this->schuleA);
        $missed = $this->old($teacher, 'pedagogy.teacher', $by);
        $confirmed = $this->old($other, 'pedagogy.teacher', $by);
        $limited = $this->old($other, 'pedagogy.short_term_substitute', $by, new DateTimeImmutable('2028-01-01T00:00:00Z'));

        $this->assertSame(['due' => 2, 'suspended' => 0, 'reported' => 0], $this->runAt('2027-05-31T22:30:00Z'), '1. Juni in der Schweiz');
        $this->assertSame(2, (int) DB::table('access_notices')->where('kind', 'review_due')->sole()->reviews_open);
        $this->runAt('2027-06-02T02:00:00Z');
        $this->assertSame(['review_due'], $this->notices(), 'höchstens alle 30 Tage');

        $review = app(AssignmentReview::class);
        $this->assertCount(2, $review->due((string) $this->schuleA->id));
        app(RoleAssignments::class)->review($confirmed, $by, 'SCH-2027-1', 'test-op');
        $this->assertSame([$missed->id], array_map(fn (RoleAssignment $a) => $a->id, $review->due((string) $this->schuleA->id)));
        $this->assertSame($by->id, $confirmed->fresh()?->reviewed_by);

        $this->assertSame(0, $this->runAt('2027-08-30T21:30:00Z')['suspended'], '30. August in der Schweiz: noch nicht');
        $this->assertSame(['due' => 0, 'suspended' => 1, 'reported' => 0], $this->runAt('2027-08-30T22:30:00Z'));
        $this->assertSame(RoleAssignment::SUSPENDED, $missed->fresh()?->state);
        $this->assertSame([RoleAssignment::ACTIVE, RoleAssignment::ACTIVE], [$confirmed->fresh()?->state, $limited->fresh()?->state], 'befristete enden von selbst');
        $this->assertSame('locked', DB::table('access_changes')->where('ref', strtolower((string) $missed->id))->value('effect'), 'Module erfahren die Sperre');

        $future = $this->old($other, 'pedagogy.subject_teacher', $by);
        DB::table('role_assignments')->where('id', $future->id)->update(['valid_from' => '2027-09-15 00:00:00']);
        $this->runAt('2027-08-31T10:00:00Z');
        $this->assertSame(RoleAssignment::ACTIVE, $future->fresh()?->state, 'noch nicht begonnen');
        $this->runAt('2027-09-15T10:00:00Z');
        $this->assertSame(RoleAssignment::ACTIVE, $future->fresh()?->state, 'eben erst begonnen');

        Carbon::setTestNow('2027-08-31T12:00:00Z');
        app(RoleAssignments::class)->resume($missed->refresh(), 'SCH-2027-2', 'test-op');
        $this->assertSame(0, $this->runAt('2027-08-31T22:30:00Z')['suspended'], 'entsperrt heisst überprüft');
    }

    public function test_the_last_authority_is_reported_and_escalated_but_never_suspended(): void
    {
        $by = $this->person('410', $this->schuleA);
        $admin = $this->old($this->person('411', $this->schuleA), 'org_admin', $by);

        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 1], $this->runAt('2027-09-01T02:00:00Z'));
        $this->assertSame(0, $this->runAt('2027-09-02T02:00:00Z')['reported'], 'einmal je Stufe');
        $this->assertSame(1, $this->runAt('2027-10-01T02:00:00Z')['reported']);
        $this->assertSame(0, $this->runAt('2027-10-02T02:00:00Z')['reported']);
        $this->assertSame(['review_overdue', 'review_escalated'], $this->notices());
        $this->assertSame(RoleAssignment::ACTIVE, $admin->fresh()?->state);
    }

    public function test_two_unconfirmed_admins_never_suspend_each_other_away(): void
    {
        $by = $this->person('420', $this->schuleA);
        $first = $this->old($this->person('421', $this->schuleA), 'org_admin', $by);
        $second = $this->old($this->person('422', $this->schuleA), 'org_admin', $by);

        $this->assertSame(['due' => 0, 'suspended' => 1, 'reported' => 1], $this->runAt('2027-09-01T02:00:00Z'));
        $this->assertCount(1, array_filter([$first->fresh(), $second->fresh()], fn (?RoleAssignment $a) => $a?->state === RoleAssignment::ACTIVE));
    }

    public function test_rollback_keeps_the_rules_of_the_tables(): void
    {
        $migration = require database_path('migrations/2026_12_22_200000_assignment_reviews.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('role_assignments', 'reviewed_at'));
        if (DB::getDriverName() === 'sqlite') {
            $sql = (string) DB::scalar("select sql from sqlite_master where type = 'table' and name = 'role_assignments'");
            $this->assertStringContainsString('STRICT', strtoupper($sql));
            $this->assertStringContainsString('check', strtolower($sql));
        }
        $this->assertTrue(app(AccessNotices::class)->reviewsDue((string) $this->schuleA->id, 1));
    }

    public function test_nobody_reviews_their_own_assignment_and_outsiders_review_nothing(): void
    {
        $by = $this->person('430', $this->schuleA);
        $teacher = $this->person('431', $this->schuleA);
        $assignment = $this->old($teacher, 'pedagogy.teacher', $by);
        foreach ([$teacher, $this->person('432', $this->schuleB)] as $reviewer) {
            try {
                app(RoleAssignments::class)->review($assignment, $reviewer, 'SCH-2027-3', 'test-op');
                $this->fail('Bestätigung hätte scheitern müssen');
            } catch (ProblemException) {
                $this->assertNull($assignment->fresh()?->reviewed_at);
            }
        }
        $this->assertSame(1, Membership::query()->where('account_id', $by->id)->count());
    }

    public function test_command_confirms_with_an_order_and_lists_what_is_open(): void
    {
        $by = $this->person('440', $this->schuleA);
        $assignment = $this->old($this->person('441', $this->schuleA), 'pedagogy.teacher', $by);
        Carbon::setTestNow('2027-06-10T08:00:00Z');
        $args = ['action' => 'review', 'assignment' => $assignment->id, '--reviewed-by' => $by->id, '--operator' => 'test-op'];

        $this->artisan('ident:assign', ['action' => 'due', '--org' => $this->schuleA->id, '--operator' => 'test-op'])
            ->expectsOutputToContain((string) $assignment->id)->assertSuccessful();
        $this->artisan('ident:assign', $args)->assertFailed();
        $this->artisan('ident:assign', [...$args, '--order' => 'SCH-2027-4'])->assertSuccessful();
        $this->assertNotNull($assignment->fresh()?->reviewed_at);
        $this->artisan('ident:assign', ['action' => 'review-run', '--operator' => 'planer'])->expectsOutputToContain('0 offen')->assertSuccessful();
    }
}
