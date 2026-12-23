<?php

namespace Tests\Feature;

use App\Access\AccessChanges;
use App\Access\AccessConfigurations;
use App\Access\AccessRegister;
use App\Access\OrganizationAccess;
use App\Access\OrganizationRoles;
use App\Access\RoleAssignments;
use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\OrganizationRole;
use App\Models\OutboxEvent;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Anpassung durch die Schule (#36 T6; R4, R11, R15, R24, R31, R39, R40, E74). Nur erfundene Daten. */
final class AccessConfigurationsTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    private const ORDER = 'SCH-2026-60';

    /** @param  array<string, list<string>|null>  $changes */
    private function draft(array $changes, Account $by, bool $update = false): AccessConfiguration
    {
        return app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, $changes, $update, $by, self::ORDER, 'test-op');
    }

    private function publish(AccessConfiguration $c, ?Account $approver = null): void
    {
        $service = app(AccessConfigurations::class);
        $service->validate($c, self::ORDER, 'test-op');
        if ($approver !== null) {
            $service->submit($c, self::ORDER, 'test-op');
            $service->approve($c, $approver, self::ORDER, 'test-op');
        }
        $service->publish($c, self::ORDER, 'test-op');
    }

    /** @param  callable(): mixed  $step */
    private function refused(callable $step, string $contains): void
    {
        try {
            $step();
        } catch (ProblemException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail("Hätte scheitern müssen: {$contains}");
    }

    /** @return array<string, mixed> */
    private function rolesInToken(string $subject): array
    {
        return self::appended($this->claims(['user' => ['id' => $subject], 'application' => ['client_id' => 'client-glossary']])->assertOk())['eduksx_roles'];
    }

    private function refusedToken(string $subject): void
    {
        $this->claims(['user' => ['id' => $subject], 'application' => ['client_id' => 'client-glossary']])->assertOk()->assertJsonPath('forwardedStatusCode', 403);
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private function update(callable $change): void
    {
        $this->travel(2)->seconds();   // zuletzt freigegeben gilt, auf die Sekunde genau
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $change(self::access())]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, (string) $register->pending($this->glossary)[0]->fingerprint, 'test-op'));
    }

    public function test_published_mapping_reaches_token_and_module_with_the_same_version(): void
    {
        $token = $this->moduleInstance('config-a', 'ident:access.state', $this->schuleA);
        $by = $this->person('500', $this->schuleA);
        $teacher = $this->person('501', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        $template = $this->rolesInToken('501');

        $draft = $this->draft(['pedagogy.teacher' => []], $by);
        $this->assertCount(1, $this->rolesInToken('501')['modules']['glossary'], 'ein Entwurf gibt und nimmt nichts');
        $this->publish($draft);

        $this->refusedToken('501');   // keine Zuordnung
        $state = $this->getJson('/api/v1/access/state?organization_id='.$this->schuleA->id, ['Authorization' => "Bearer {$token}"])->assertOk()->json();
        $version = $state['configuration_version'];
        $this->assertNotSame($template['version'], $version, 'E56');
        $since = $this->getJson('/api/v1/access/state?since=0&organization_id='.$this->schuleA->id, ['Authorization' => "Bearer {$token}"])->assertOk()->json();
        $this->assertSame([], Schemas::errors('access-state', $since, 'v2'));
        $event = json_decode((string) OutboxEvent::query()->where('type', 'ident.access.changed')->sole()->payload, true);
        $this->assertSame([['kind' => 'configuration', 'effect' => 'replaced', 'id' => $version]], $event['data']['changes']);

        // zurück zur Vorlage: wieder die Version der Vorlage, eine Sperre bleibt (R39)
        app(RoleAssignments::class)->suspend($assignment, self::ORDER, 'test-op');
        $this->publish($this->draft(['pedagogy.teacher' => null], $by));
        $this->refusedToken('501');   // gesperrt bleibt gesperrt
        $this->grant($this->person('502', $this->schuleA), 'pedagogy.teacher', $by);
        $this->assertSame($template['version'], $this->rolesInToken('502')['version'], 'E56');
        $this->assertSame(1, AccessConfiguration::query()->where('state', AccessConfiguration::PUBLISHED)->count());
    }

    public function test_protected_rights_need_an_independent_second_person(): void
    {
        $by = $this->person('510', $this->schuleA);
        $approver = $this->person('511', $this->schuleA);
        $teacher = $this->person('512', $this->schuleA);
        $this->grant($teacher, 'pedagogy.teacher', $by);
        $service = app(AccessConfigurations::class);
        $draft = $this->draft(['pedagogy.teacher' => ['reader', 'exporter']], $by);

        $impact = $service->validate($draft, self::ORDER, 'test-op');
        $this->assertTrue($impact['approval']);
        $this->assertSame(['terms.export_sensitive'], $impact['roles']['pedagogy.teacher']['gained']);
        $this->refused(fn () => $service->publish($draft, self::ORDER, 'test-op'), 'zweiten Person');
        $service->submit($draft, self::ORDER, 'test-op');
        $this->refused(fn () => $service->approve($draft, $by, self::ORDER, 'test-op'), 'niemand selbst');
        $this->refused(fn () => $service->approve($draft, $teacher, self::ORDER, 'test-op'), 'Rechte gewinnt');
        $this->refused(fn () => $service->approve($draft, $this->person('513', $this->schuleB), self::ORDER, 'test-op'), 'Zugehörigkeit');
        $service->approve($draft, $approver, self::ORDER, 'test-op');
        $service->publish($draft, self::ORDER, 'test-op');
        $this->assertSame(['reader', 'exporter'], app(OrganizationAccess::class)->for($this->glossary, (string) $this->schuleA->id)['function_roles']['pedagogy.teacher'] ?? null);
        $this->assertSame(['reader'], app(OrganizationAccess::class)->for($this->glossary, (string) $this->schuleB->id)['function_roles']['pedagogy.teacher'] ?? null, 'nur diese Schule');

        $new = $this->person('514', $this->schuleA);
        $this->assertSame(RoleAssignment::REQUESTED, $this->grant($new, 'pedagogy.teacher', $by, null, null, new DateTimeImmutable('+30 days'))->state, 'die Rolle ist in dieser Schule jetzt sensibel');
    }

    public function test_own_role_never_gains_without_a_second_person(): void
    {
        $by = $this->person('520', $this->schuleA);
        $this->grant($by, 'administration.facilities', $this->person('521', $this->schuleA));
        $draft = $this->draft(['administration.facilities' => ['reader']], $by);

        $this->assertTrue(app(AccessConfigurations::class)->validate($draft, self::ORDER, 'test-op')['approval'], 'R15');
    }

    public function test_approval_is_bound_to_content_base_and_manifest(): void
    {
        $this->moduleInstance('config-b', 'ident:access.state', $this->schuleA);
        $by = $this->person('530', $this->schuleA);
        $service = app(AccessConfigurations::class);
        $first = $this->draft(['administration.facilities' => ['reader']], $by);
        $second = $this->draft(['administration.hr' => ['reader']], $by);
        $service->validate($first, self::ORDER, 'test-op');
        $service->validate($second, self::ORDER, 'test-op');
        $service->publish($first, self::ORDER, 'test-op');
        $this->assertSame(AccessConfiguration::REJECTED, $second->fresh()?->state, 'alte Basis');
        $this->refused(fn () => $service->publish($second, self::ORDER, 'test-op'), 'nicht möglich');

        $third = $this->draft(['administration.hr' => ['reader']], $by);
        $service->validate($third, self::ORDER, 'test-op');
        $this->update(function (array $access): array {
            $access['abilities']['terms.comment'] = self::ability(['label' => 'Kommentieren']);
            $access['roles']['reader'][] = 'terms.comment';

            return $access;
        });
        $this->refused(fn () => $service->publish($third, self::ORDER, 'test-op'), 'neu validieren');
        $service->validate($third, self::ORDER, 'test-op');
        $service->publish($third, self::ORDER, 'test-op');
        $this->assertSame(['administration.facilities' => ['reader'], 'administration.hr' => ['reader']], $third->fresh()?->content);
    }

    public function test_an_update_of_the_template_waits_for_the_school_but_removals_do_not(): void
    {
        $this->moduleInstance('config-c', 'ident:access.state', $this->schuleA);
        $by = $this->person('540', $this->schuleA);
        $approver = $this->person('541', $this->schuleA);
        $this->grant($this->person('542', $this->schuleA), 'pedagogy.teacher', $by);
        $before = $this->rolesInToken('542')['version'];
        $this->update(function (array $access): array {
            $access['roles']['editor'] = ['terms.read'];
            $access['function_roles']['pedagogy.teacher'] = ['reader', 'editor'];

            return $access;
        });

        $roles = $this->rolesInToken('542');
        $this->assertSame(['reader'], array_column($roles['modules']['glossary'], 'role'), 'E74');
        $this->assertNotSame($before, $roles['version']);
        $this->assertSame($roles['version'], app(AccessChanges::class)->state((string) $this->schuleA->id, 'glossary', null)['configuration_version']);
        $this->assertSame(1, DB::table('access_changes')->where('kind', 'configuration')->count(), 'das Modul erfährt die neue Version');
        $this->assertArrayHasKey('@template', app(AccessConfigurations::class)->waiting($this->glossary, (string) $this->schuleA->id));

        $plain = $this->draft(['administration.hr' => ['reader']], $by);
        $this->publish($plain);
        $this->assertSame(['reader'], array_column($this->rolesInToken('542')['modules']['glossary'], 'role'), 'nur ausdrücklich übernehmen');
        $accept = $this->draft([], $by, true);
        $this->assertTrue(app(AccessConfigurations::class)->validate($accept, self::ORDER, 'test-op')['approval'], 'immer zu zweit');
        $this->publish($accept, $approver);
        $this->assertSame(['reader', 'editor'], array_column($this->rolesInToken('542')['modules']['glossary'], 'role'));

        $this->update(function (array $access): array {
            $access['function_roles']['pedagogy.teacher'] = [];

            return $access;
        });
        $this->refusedToken('542');   // Entferntes ist sofort weg
    }

    public function test_restricted_processing_never_reaches_administration_even_through_an_update(): void
    {
        $this->moduleInstance('config-d', 'ident:access.state', $this->schuleA);
        $by = $this->person('550', $this->schuleA);
        $this->update(function (array $access): array {
            $access['roles']['keeper'] = ['terms.read'];

            return $access;
        });
        $this->publish($this->draft(['org_admin' => ['reader', 'keeper'], 'governance.data_owner' => ['keeper']], $by, true));
        $restrict = function (array $access): array {
            $access['abilities']['terms.restrict_processing'] = self::ability(['inheritable' => false, 'delegable' => false,
                'protection' => 'privileged', 'approval' => true, 'step_up' => true, 'expiry_required' => true,
                'scope_types' => ['organization'], 'label' => 'Bearbeitung einschränken']);
            $access['roles']['keeper'] = ['terms.restrict_processing'];

            return $access;
        };
        $this->update($restrict);
        $mapping = app(OrganizationAccess::class)->for($this->glossary, (string) $this->schuleA->id)['function_roles'] ?? [];
        $this->assertSame(['reader'], $mapping['org_admin'], 'A7');
        $this->assertSame(['keeper'], $mapping['governance.data_owner']);
        $this->refused(fn () => $this->draft(['ict.system_admin' => ['keeper']], $by), 'eingeschränkte Bearbeitung');
    }

    public function test_own_roles_inherit_are_assignable_and_archived_only_without_dependencies(): void
    {
        $by = $this->person('560', $this->schuleA);
        $head = $this->person('561', $this->schuleA);
        $this->moduleInstance('config-e', 'ident:access.assignments', $this->schuleA);
        $roles = app(OrganizationRoles::class);
        $key = 'org.pedagogy.cycle3_head';
        $this->refused(fn () => $this->grant($head, $key, $by), 'gibt es in dieser Organisation nicht');
        $this->refused(fn () => $roles->create($this->schuleA, 'org.board.cycle3', 'pedagogy.teacher', 'Falscher Bereich', $by, self::ORDER, 'test-op'), 'Bereich');
        $role = $roles->create($this->schuleA, $key, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', $by, self::ORDER, 'test-op');
        $this->refused(fn () => $this->grant($this->person('562', $this->schuleB), $key, $by, null, $this->schuleB), 'Zugehörigkeit');

        $assignment = $this->grant($head, $key, $by);
        $entries = $this->rolesInToken('561')['modules']['glossary'];
        $this->assertSame([['reader', true, 'pedagogy.teacher']], array_map(fn (array $e) => [$e['role'], $e['inherited'], $e['source_role']], $entries));
        $this->refused(fn () => $roles->archive($role, self::ORDER, 'test-op'), '1 Zuweisung');
        app(RoleAssignments::class)->revoke($assignment, self::ORDER, 'test-op');
        $roles->archive($role, self::ORDER, 'test-op');
        $this->refused(fn () => $this->grant($head, $key, $by), 'gibt es in dieser Organisation nicht');
        $this->refused(fn () => $roles->create($this->schuleA, $key, 'pedagogy.teacher', 'Noch einmal', $by, self::ORDER, 'test-op'), 'nie neu vergeben');
    }

    public function test_own_roles_follow_the_separation_and_expiry_of_their_base_role(): void
    {
        $by = $this->person('580', $this->schuleA);
        $person = $this->person('581', $this->schuleA);
        $roles = app(OrganizationRoles::class);
        $roles->create($this->schuleA, 'org.ict.deputy', 'ict.system_admin', 'Stellvertretung ICT', $by, self::ORDER, 'test-op');
        $roles->create($this->schuleA, 'org.pedagogy.trainee', 'pedagogy.intern', 'Praktikum Mittelstufe', $by, self::ORDER, 'test-op');
        $this->grant($person, 'org.ict.deputy', $by, null, null, new DateTimeImmutable('+30 days'));

        $this->refused(fn () => $this->grant($person, 'governance.auditor', $by, null, null, new DateTimeImmutable('+30 days')), '');
        $this->refused(fn () => $this->grant($by, 'org.pedagogy.trainee', $person), 'Enddatum');
    }

    public function test_approval_lapses_when_the_approver_would_gain_or_is_gone(): void
    {
        $by = $this->person('590', $this->schuleA);
        $approver = $this->person('591', $this->schuleA);
        $service = app(AccessConfigurations::class);
        $draft = $this->draft(['administration.facilities' => ['exporter']], $by);
        $service->validate($draft, self::ORDER, 'test-op');
        $service->submit($draft, self::ORDER, 'test-op');
        $service->approve($draft, $approver, self::ORDER, 'test-op');
        $this->grant($approver, 'administration.facilities', $by);
        $this->refused(fn () => $service->publish($draft, self::ORDER, 'test-op'), 'nicht mehr unabhängig');
    }

    public function test_a_role_of_the_school_never_gains_a_right_without_a_second_person(): void
    {
        $by = $this->person('595', $this->schuleA);
        app(OrganizationRoles::class)->create($this->schuleA, 'org.administration.keys', 'administration.facilities', 'Schlüsselverwaltung', $by, self::ORDER, 'test-op');
        $service = app(AccessConfigurations::class);

        $impact = $service->validate($this->draft(['org.administration.keys' => ['reader']], $by), self::ORDER, 'test-op');
        $this->assertNotSame([], $impact['roles']['org.administration.keys']['gained']);
        $this->assertTrue($impact['approval'], 'auch bei Rechten der Schutzklasse normal (R15)');
        $this->assertFalse($service->validate($this->draft(['pedagogy.class_teacher' => ['reader']], $by), self::ORDER, 'test-op')['approval']);
    }

    public function test_commands_walk_through_a_change(): void
    {
        $by = $this->person('570', $this->schuleA);
        $this->moduleInstance('config-f', 'ident:access.state', $this->schuleA);
        $base = ['--operator' => 'test-op', '--order' => self::ORDER];
        $where = ['--org' => $this->schuleA->id, '--module' => 'glossary'];

        $this->artisan('ident:access-config', ['action' => 'maintain', '--operator' => 'planer'])->expectsOutputToContain('1 Ausgangsstände')->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'role-create', ...$base, '--org' => $this->schuleA->id, '--role' => 'org.pedagogy.media_lead',
            '--parent' => 'pedagogy.teacher', '--name' => 'Medienverantwortung', '--requested-by' => $by->id])->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'draft', ...$base, ...$where, '--map' => ['org.pedagogy.media_lead=reader', 'pedagogy.teacher='], '--requested-by' => $by->id])->assertSuccessful();
        $id = AccessConfiguration::query()->where('state', AccessConfiguration::DRAFT)->sole()->id;
        $this->artisan('ident:access-config', ['action' => 'publish', 'configuration' => $id, ...$base])->assertFailed();
        $this->artisan('ident:access-config', ['action' => 'validate', 'configuration' => $id, ...$base])->expectsOutputToContain('Ohne zweite Person')->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'publish', 'configuration' => $id, ...$base])->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'show', ...$where, '--operator' => 'test-op'])->expectsOutputToContain('Medienverantwortung')->assertSuccessful();
        $this->artisan('ident:access-config', ['action' => 'role-archive', ...$base, '--org' => $this->schuleA->id, '--role' => 'org.pedagogy.media_lead'])->assertFailed();
        $this->assertSame(1, OrganizationRole::query()->whereNull('archived_at')->count());
    }
}
