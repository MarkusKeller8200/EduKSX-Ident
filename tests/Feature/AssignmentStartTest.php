<?php

namespace Tests\Feature;

use App\Access\AccessConfigurations;
use App\Access\AccountAccess;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Claims\AssignmentStart;
use App\Models\AccessConfiguration;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Beginn einer Zuweisung im Token (#168, KONZEPT-ROLLEN §8h MX22). Nur erfundene Daten. */
final class AssignmentStartTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const ORDER = 'SCH-2026-168';

    protected function setUp(): void
    {
        $this->rolesSetUp();
        // weit in der Zukunft: die Vorlagen setzen Freigaben und Beginn nach der echten Uhr
        $this->travelTo(Carbon::parse('2036-01-10T23:30:00Z'));
        $this->moduleInstance('glossary-start', 'ident:access.state', $this->schuleA);
        app(AccessConfigurations::class)->baselines();   // wie der tägliche Lauf
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $subject, string $claim = 'eduksx_roles'): array
    {
        $claims = self::appended($this->claims(['user' => ['id' => $subject], 'application' => ['client_id' => 'client-glossary']])->assertOk());

        return $claims[$claim]['modules']['glossary'] ?? [];
    }

    private function enable(): void
    {
        config(['ident.valid_from_modules' => ['glossary']]);
    }

    public function test_only_an_enabled_module_receives_the_day(): void
    {
        $by = $this->person('860', $this->schuleA);
        $this->grant($this->person('861', $this->schuleA), 'pedagogy.teacher', $by);

        $this->assertArrayNotHasKey(AssignmentStart::KEY, $this->entries('861')[0], 'Vorgabe aus: ältere Module weisen das Feld ab');
        config(['ident.valid_from_modules' => ['registry']]);
        $this->assertArrayNotHasKey(AssignmentStart::KEY, $this->entries('861')[0]);
        $this->enable();
        $this->assertSame('2036-01-10', $this->entries('861')[0][AssignmentStart::KEY], 'nur der Tag, UTC');
    }

    public function test_the_day_is_at_most_thirty_days_back(): void
    {
        $this->enable();
        $by = $this->person('862', $this->schuleA);
        $this->grant($this->person('863', $this->schuleA), 'pedagogy.teacher', $by);

        $this->travelTo(Carbon::parse('2036-02-09T12:00:00Z'));
        $this->assertSame('2036-01-10', $this->entries('863')[0][AssignmentStart::KEY]);
        $this->travelTo(Carbon::parse('2036-02-15T12:00:00Z'));
        $this->assertSame('2036-01-16', $this->entries('863')[0][AssignmentStart::KEY]);
    }

    public function test_a_backdated_assignment_counts_from_the_decision(): void
    {
        $this->enable();
        $by = $this->person('864', $this->schuleA);
        $teacher = $this->person('865', $this->schuleA);
        app(RoleAssignments::class)->request($this->schuleA, $teacher, 'pedagogy.teacher', ['organization' => (string) $this->schuleA->id],
            new DateTimeImmutable('2035-12-25T00:00:00Z'), null, null, $by, self::ORDER, 'op-1');

        $this->assertSame('2036-01-10', $this->entries('865')[0][AssignmentStart::KEY], 'vor dem Entscheid gab es kein Recht');
    }

    public function test_unlocking_and_granting_again_start_anew(): void
    {
        $this->enable();
        $by = $this->person('866', $this->schuleA);
        $teacher = $this->person('867', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        $service = app(RoleAssignments::class);

        $this->travelTo(Carbon::parse('2036-01-15T09:00:00Z'));
        $service->suspend($assignment, self::ORDER, 'op-1');
        $this->assertSame([], $this->entries('867'));
        $this->travelTo(Carbon::parse('2036-01-18T09:00:00Z'));
        $service->resume($assignment->refresh(), self::ORDER, 'op-1');
        $this->assertSame('2036-01-18', $this->entries('867')[0][AssignmentStart::KEY]);

        $this->travelTo(Carbon::parse('2036-01-20T09:00:00Z'));
        $service->review($assignment->refresh(), $by, self::ORDER, 'op-1');
        $this->assertSame('2036-01-18', $this->entries('867')[0][AssignmentStart::KEY], 'eine Bestätigung unterbricht nicht');

        $service->revoke($assignment->refresh(), self::ORDER, 'op-1');
        $this->travelTo(Carbon::parse('2036-01-22T09:00:00Z'));
        $this->grant($teacher, 'pedagogy.teacher', $by);
        $this->assertSame('2036-01-22', $this->entries('867')[0][AssignmentStart::KEY]);
    }

    public function test_a_locked_account_does_not_restart_the_day_and_the_unlocking_is_forgotten(): void
    {
        $this->enable();
        $by = $this->person('868', $this->schuleA);
        $teacher = $this->person('869', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        $service = app(RoleAssignments::class);

        $this->travelTo(Carbon::parse('2036-01-15T09:00:00Z'));
        app(AccountAccess::class)->lock($teacher, 'locked');
        app(AccountAccess::class)->unlock($teacher, 'locked');
        $this->assertSame('2036-01-10', $this->entries('869')[0][AssignmentStart::KEY]);

        $service->suspend($assignment->refresh(), self::ORDER, 'op-1');
        $service->resume($assignment->refresh(), self::ORDER, 'op-1');
        $service->purge(Carbon::parse('2036-02-14T09:00:00Z'));
        $this->assertNotNull($assignment->refresh()->resumed_at);
        $service->purge(Carbon::parse('2036-02-16T09:00:00Z'));
        $this->assertNull($assignment->refresh()->resumed_at, 'nur so lange wie nötig');
    }

    public function test_platform_roles_carry_the_day_too(): void
    {
        $this->hybridManifest();
        $this->enable();
        [$a, $b, $c] = [$this->person('870'), $this->person('871'), $this->person('872')];
        $service = app(PlatformAssignments::class);
        $request = $service->request($this->glossary, $a, 'platform_admin', new DateTimeImmutable('2036-05-01T00:00:00Z'), $b, self::ORDER, 'op-1');
        $this->travelTo(Carbon::parse('2036-01-14T09:00:00Z'));
        $assignment = $service->approve($request, $c, self::ORDER, 'op-2');
        $this->assertSame('2036-01-14', $this->entries('870', 'eduksx_platform')[0][AssignmentStart::KEY], 'ab der Bestätigung, nicht ab dem Antrag');

        $service->suspend($assignment->refresh(), self::ORDER, 'op-1');
        $this->travelTo(Carbon::parse('2036-01-16T09:00:00Z'));
        $assignment = $service->resume($assignment->refresh(), $b, self::ORDER, 'op-2');
        $this->assertSame(RoleAssignment::ACTIVE, $assignment->state);
        $this->assertSame('2036-01-16', $this->entries('870', 'eduksx_platform')[0][AssignmentStart::KEY]);

        $this->travelTo(Carbon::parse('2036-02-17T09:00:00Z'));
        $service->run('test-op');
        $this->assertNull($assignment->refresh()->resumed_at, 'nur so lange wie nötig');
    }

    public function test_the_first_unconfirmed_mapping_counts_and_a_confirmed_change_does_not(): void
    {
        $this->enable();
        DB::table('access_configurations')->delete();
        $by = $this->person('873', $this->schuleA);
        $this->grant($this->person('874', $this->schuleA), 'pedagogy.teacher', $by);
        $this->travelTo(Carbon::parse('2036-01-20T09:00:00Z'));
        $this->assertSame('2036-01-20', $this->entries('874')[0][AssignmentStart::KEY], 'noch kein Stand festgehalten');
        app(AccessConfigurations::class)->baselines();
        $this->travelTo(Carbon::parse('2036-01-25T09:00:00Z'));
        $this->assertSame('2036-01-20', $this->entries('874')[0][AssignmentStart::KEY], 'niemand hat den ersten Stand bestätigt');

        $service = app(AccessConfigurations::class);
        $c = $service->draft($this->schuleA, $this->glossary, ['pedagogy.teacher' => ['reader', 'exporter']], false, $by, self::ORDER, 'op-1');
        $this->assertTrue($service->validate($c, self::ORDER, 'op-1')['approval']);
        $service->submit($c, self::ORDER, 'op-1');
        $service->approve($c, $this->person('875', $this->schuleA), self::ORDER, 'op-2');
        $service->publish($c, self::ORDER, 'op-1');
        $days = array_unique(array_column($this->entries('874'), AssignmentStart::KEY));
        $this->assertSame(['2036-01-20'], $days, 'eine bestätigte Änderung beginnt nicht neu (R15)');

        AccessConfiguration::query()->where('base_version', 0)->delete();   // nach der Aufbewahrungsfrist
        $this->travelTo(Carbon::parse('2036-01-26T09:00:00Z'));
        $this->assertSame('2036-01-10', $this->entries('874')[0][AssignmentStart::KEY]);
    }
}
