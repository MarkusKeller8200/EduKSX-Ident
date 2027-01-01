<?php

namespace Tests\Feature;

use App\Access\AccessConfigurations;
use App\Access\AssignableRoles;
use App\Access\MemberModules;
use App\Access\ModuleRoleRefused;
use App\Access\ModuleRoles;
use App\Access\ModuleRoleUpkeep;
use App\Access\RoleAssignments;
use App\Instances\AccountForms;
use App\Membership\Memberships;
use App\Models\AccessConfiguration;
use App\Models\Membership;
use App\Models\ModuleAssignment;
use App\Models\ModuleInstance;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use App\Passkeys\PasskeyDuty;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ModuleRoleFixtures;
use Tests\TestCase;

/** Rollen eines Moduls im Modul vergeben (#183; Architektur KONZEPT-ROLLEN §8m VM1–VM21). Nur erfundene Daten. */
final class ModuleRoleGrantTest extends TestCase
{
    use ModuleRoleFixtures;
    use RefreshDatabase;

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

    // --- Manifest (VM3, VM18) ---

    public function test_manifest_key_accepts_only_functional_roles(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertSame([], AccessManifest::problems(self::manifest([])));
        $this->assertSame(['editor', 'lead'], AssignableRoles::marked(self::manifest()));
        $this->assertNull(AssignableRoles::marked(self::manifest(null)));
        foreach ([['exporter'], ['unbekannt'], ['editor', 'editor'], 'editor', [1]] as $bad) {
            $this->assertNotSame([], AccessManifest::problems([...self::manifest(), 'assignable_roles' => $bad]), (string) json_encode($bad));
        }
        $this->assertMatchesSpec(self::manifest(), 'module-manifest', '#/properties/access');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function excludedRights(): array
    {
        return [
            'Dienst' => [['actors' => ['service']]],
            'Rechteverwaltung' => [['category' => 'access']],
            'Kontrolle' => [['category' => 'governance']],
            'Schutzklasse des Systems' => [['protection' => 'system']],
            'schützenswert' => [['sensitive' => true, 'protection' => 'privileged']],
            'nicht für die ganze Schule' => [['scope_types' => ['class']]],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('excludedRights')]
    public function test_excluded_right_makes_role_unassignable(array $change): void
    {
        $access = self::manifest();
        $access['abilities']['terms.edit'] = [...$access['abilities']['terms.edit'], ...$change];
        $this->assertNotNull(AssignableRoles::excluded($access, 'editor'));
        $this->assertNull(AssignableRoles::excluded($access, 'lead'));
    }

    public function test_access_role_governance_role_and_readers_of_the_log_are_excluded(): void
    {
        $access = self::manifest();
        $access['roles']['member'] = [];
        $access['roles']['audit'] = ['terms.read'];
        $access['function_roles']['governance.data_owner'] = ['audit'];
        $this->assertNotNull(AssignableRoles::excluded($access, 'member'));
        $this->assertNotNull(AssignableRoles::excluded($access, 'audit'));
        $this->assertNull(AssignableRoles::excluded($access, 'editor'));
        $access['function_roles']['governance.data_owner'][] = 'editor';   // auch gemischt zugeordnet
        $this->assertNotNull(AssignableRoles::excluded($access, 'editor'));
        foreach (['governance.security_officer', 'governance.data_protection_officer', 'pupil.student', 'provider.it_admin', 'board.president', 'unbekannt'] as $role) {
            $this->assertFalse(AssignableRoles::mayGrant($role, []), $role);
        }
        $this->assertTrue(AssignableRoles::mayGrant('administration.clerk', []));
        $this->assertTrue(AssignableRoles::mayGrant('org.verwaltung', ['org.verwaltung' => 'administration.clerk']));
    }

    // --- Freigabe der Schule (VM3, VM4, VM16, VM19) ---

    public function test_nothing_is_assignable_without_release_of_the_school(): void
    {
        $this->assertSame([], $this->state()['released']['assignable_roles']);
        $this->denied(fn () => $this->step('assign', $this->teacher, 'lead'), 'no_right');
        config(['ident.module_roles.enabled' => false]);
        $this->assertArrayNotHasKey('assignable_roles', $this->state()['released']);
    }

    public function test_release_needs_task_confirmation_and_an_independent_second_person(): void
    {
        $this->refused(fn () => $this->draft(confirmed: false), 'Bestätigung');
        $this->refused(fn () => $this->draft(task: ' '), 'Aufgabe');
        $this->refused(fn () => $this->draft(['reader']), 'kennzeichnet sie nicht');
        $this->refused(fn () => $this->draft(['editor'], []), 'mindestens eine Funktionsrolle');
        $this->refused(fn () => $this->draft(['editor'], ['governance.data_owner']), 'nur an Mitarbeitende');

        $before = $this->state();
        $c = $this->draft(['editor'], ['org_admin', 'administration.clerk']);
        $service = app(AccessConfigurations::class);
        $this->assertTrue($service->validate($c, self::ORDER, 'test-op')['approval']);
        $this->assertSame(['gained' => ['editor'], 'lost' => [], 'granters_gained' => ['administration.clerk', 'org_admin'], 'granters_lost' => []],
            $service->validate($c, self::ORDER, 'test-op')['assignable']);
        $service->submit($c, self::ORDER, 'test-op');
        $other = $this->person('910', $this->schuleA);
        $this->give($other, 'org_admin', $this->owner);
        $this->refused(fn () => $service->approve($c, $other, self::ORDER, 'test-op'), 'selbst vergeben darf');
        $service->approve($c, $this->owner, self::ORDER, 'test-op');
        $service->publish($c, self::ORDER, 'test-op');

        $after = $this->state();
        $this->assertSame(['editor'], $after['released']['assignable_roles']);
        $this->assertNotSame($before['configuration_version'], $after['configuration_version']);
    }

    public function test_module_with_account_form_is_excluded(): void
    {
        DB::table('module_instances')->update(['account_form' => 'account']);
        $this->refused(fn () => $this->draft(), 'Schule nicht beim Konto');
    }

    // --- Vergeben (VM4 bis VM6) ---

    public function test_ordinary_role_is_effective_at_once_and_appears_with_its_origin(): void
    {
        $this->release();
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));
        $caretaker = $this->person('911', $this->schuleA);
        $this->assertSame([], $this->token($caretaker), 'ohne Zuweisung kein Token');

        $this->assertSame('assigned', $this->step('assign', $caretaker, 'editor', 30));
        $entry = $this->token($caretaker)['modules']['glossary'][0];
        $this->assertSame(['editor', 'module', false], [$entry['role'], $entry['origin'], $entry['inherited']]);
        $this->assertArrayNotHasKey('source_role', $entry);
        $this->assertSame(['organization' => $this->schuleA->id], $entry['scopes']);
        $this->assertSame(now('Europe/Zurich')->startOfDay()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), $entry['valid_until']);
        $this->assertSame($this->assignment($caretaker)->token_id, $entry['assignment']);
        $this->assertDatabaseHas(SecurityLog::table(), ['action' => 'ident.module_role.assigned', 'organization_id' => $this->schuleA->id]);

        config(['ident.module_roles.enabled' => false]);
        $this->assertSame([], $this->token($caretaker), 'ausgeschaltet: kein neuer Eintrag');
    }

    public function test_rules_of_granting(): void
    {
        $this->release();
        $second = $this->person('912', $this->schuleA);
        $this->give($second, 'administration.clerk', $this->admin);
        $pupil = $this->person('913', $this->schuleA);
        $this->give($pupil, 'pupil.student', $this->admin);
        $outsider = $this->person('914', $this->schuleB);
        $free = $this->person('915', $this->schuleA);

        $this->denied(fn () => $this->step('assign', $this->granter, 'editor'), 'self');
        $this->denied(fn () => $this->step('assign', $second, 'editor'), 'person_grants');
        $this->denied(fn () => $this->step('assign', $pupil, 'editor'), 'not_eligible');
        $this->denied(fn () => $this->step('assign', $outsider, 'editor'), 'not_member');
        $this->denied(fn () => $this->step('assign', $free, 'reader'), 'not_released');
        $this->denied(fn () => $this->step('assign', $free, 'exporter'), 'not_released');
        $this->denied(fn () => $this->step('assign', $free, 'editor', null), 'until');
        $this->denied(fn () => $this->step('assign', $free, 'editor', 0), 'until');
        $this->denied(fn () => $this->step('assign', $free, 'editor', 370), 'until');
        $this->denied(fn () => $this->step('assign', $free, 'editor', actor: $this->admin), 'no_right');
        DB::table('account_locks')->insert(['account_id' => $this->granter->id, 'cause' => 'locked', 'created_at' => now()]);
        $this->denied(fn () => $this->step('assign', $free, 'editor'), 'no_right');
        $this->assertSame(0, ModuleAssignment::query()->count());
        $this->assertSame(11, DB::table(SecurityLog::table())->where('action', 'ident.module_role_refused')->count());
    }

    public function test_extending_keeps_the_start_and_the_identifier(): void
    {
        $this->release();
        $free = $this->person('916', $this->schuleA);
        $this->step('assign', $free, 'editor', 10);
        $first = $this->assignment($free);
        $this->travel(5)->days();
        $this->step('assign', $free, 'editor', 100);
        $now = $this->assignment($free);
        $this->assertSame([$first->id, $first->token_id, $first->valid_from?->toIso8601String()], [$now->id, $now->token_id, $now->valid_from?->toIso8601String()]);
        $this->assertSame(1, ModuleAssignment::query()->count());
        $this->assertGreaterThan($first->valid_until, $now->valid_until);
    }

    public function test_far_reaching_role_waits_for_an_independent_person(): void
    {
        $this->release();
        $free = $this->person('917', $this->schuleA);
        $this->assertSame('requested', $this->step('assign', $free, 'lead'));
        $this->assertSame([], $this->token($free));
        $this->denied(fn () => $this->step('assign', $free, 'lead'), 'in_progress');
        $request = $this->assignment($free, 'lead');
        $roles = app(ModuleRoles::class);
        $fresh = $this->person('918', $this->schuleA);
        $this->grant($fresh, 'board.president', $this->admin)->forceFill(['state' => 'active', 'valid_from' => now()->subDays(3), 'decided_at' => now()->subDays(3)])->save();
        $this->denied(fn () => $roles->approve($request, $this->granter, self::ORDER, 'test-op'), 'no_authority');
        $this->denied(fn () => $roles->approve($request, $fresh, self::ORDER, 'test-op'), 'no_authority');

        // Wer von der antragstellenden Person selbst eine Rolle erhalten hat, bestätigt 12 Monate lang nicht
        $this->step('assign', $this->owner, 'editor');
        $this->denied(fn () => $roles->approve($request, $this->owner, self::ORDER, 'test-op'), 'not_independent');
        $this->step('revoke', $this->owner, 'editor', null);
        $this->denied(fn () => $roles->approve($request, $this->owner, self::ORDER, 'test-op'), 'not_independent');

        $roles->approve($request, $this->admin, self::ORDER, 'test-op');
        $this->assertSame(['lead'], $this->roles($free));
        $row = $this->assignment($free, 'lead');
        $this->assertTrue($row->second_person);
        $this->assertSame([$this->granter->id, $this->admin->id], [$row->granted_by, $row->approved_by]);
        $this->assertNotNull(app(PasskeyDuty::class)->privilegedSince($free));
    }

    public function test_request_ends_when_the_requester_loses_the_right(): void
    {
        $this->release();
        $free = $this->person('919', $this->schuleA);
        $this->step('assign', $free, 'lead');
        app(RoleAssignments::class)->revoke(RoleAssignment::query()->where('account_id', $this->granter->id)->sole(), self::ORDER, 'test-op');
        $this->denied(fn () => app(ModuleRoles::class)->approve($this->assignment($free, 'lead'), $this->admin, self::ORDER, 'test-op'), 'no_right');
        app(ModuleRoleUpkeep::class)->maintain();
        $this->assertSame(['rejected', 'requester_lost_right'], [$this->assignment($free, 'lead')->state, $this->assignment($free, 'lead')->end_reason]);
    }

    // --- Entziehen und Ende von selbst (VM3, VM6, VM9) ---

    public function test_revoking_is_effective_at_once(): void
    {
        $this->release();
        $free = $this->person('920', $this->schuleA);
        $this->step('assign', $free, 'editor');
        $id = $this->assignment($free)->token_id;
        $this->assertSame('revoked', $this->step('revoke', $free, 'editor', null));
        $this->assertContains([$id, 'revoked'], array_map(fn (array $e): array => [$e['id'], $e['effect']], $this->state()['entries']));
        $this->assertSame([], $this->token($free));
        $this->denied(fn () => $this->step('revoke', $free, 'editor', null), 'changed');
        $this->denied(fn () => $this->step('revoke', $this->teacher, 'editor', null), 'changed');   // aus einer Funktion: nie im Modul entziehen
    }

    public function test_ends_with_membership_release_marking_and_expiry(): void
    {
        $this->release();
        $upkeep = app(ModuleRoleUpkeep::class);
        [$a, $b, $c] = [$this->person('921', $this->schuleA), $this->person('922', $this->schuleA), $this->person('923', $this->schuleA)];
        foreach ([$a, $b, $c] as $i => $person) {
            $this->step('assign', $person, 'editor', $i === 1 ? 2 : 60);
        }
        app(Memberships::class)->revoke(Membership::query()->where('account_id', $a->id)->sole(), null);
        $this->assertSame('membership_ended', $this->assignment($a)->end_reason);

        $this->travel(3)->days();
        $this->assertSame([], $this->token($b), 'abgelaufen, auch ohne Lauf');
        $this->assertSame(1, $upkeep->maintain()['changed']);
        $this->assertSame('expired', $this->assignment($b)->end_reason);

        // die Schule nimmt die Rolle zurück: ohne zweite Person, sofort
        $this->publish($this->draft(['lead']));
        $this->assertSame('release_ended', $this->assignment($c)->end_reason);
        $this->assertSame([], $this->token($c));

        $this->travel(31)->days();
        $this->assertSame(3, $upkeep->maintain()['deleted']);
        $this->assertSame(0, ModuleAssignment::query()->count());
    }

    public function test_unmarked_role_ends_and_needs_a_new_release(): void
    {
        $this->release();
        $free = $this->person('924', $this->schuleA);
        $this->step('assign', $free, 'editor');
        $this->update(self::manifest(['lead']));
        $this->assertSame([], $this->token($free));
        $this->assertSame('release_ended', $this->assignment($free)->end_reason);
        $this->update(self::manifest());
        $this->assertSame(['lead'], $this->state()['released']['assignable_roles'], 'erneut gekennzeichnet: neue Freigabe nötig');
    }

    public function test_role_that_gains_a_far_reaching_right_rests_until_confirmed(): void
    {
        $this->release();
        $free = $this->person('925', $this->schuleA);
        $this->step('assign', $free, 'editor', 60);
        $id = $this->assignment($free)->token_id;
        $access = self::manifest();
        $access['roles']['editor'][] = 'terms.publish';
        $this->update($access);
        $this->assertSame('active', $this->assignment($free)->state, 'das neue Recht wartet noch auf die Schule');
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, [], true, $this->admin, self::ORDER, 'test-op'));

        $row = $this->assignment($free);
        $this->assertSame('resting', $row->state);
        $this->assertNotSame($id, $row->token_id);
        $this->assertSame([], $this->token($free));
        app(ModuleRoles::class)->approve($row, $this->admin, self::ORDER, 'test-op');
        $this->assertSame(['editor'], $this->roles($free));
    }

    // --- Aussetzen (VM10, VM11, VM21) ---

    public function test_suspending_removes_one_role_from_every_source_at_once(): void
    {
        $this->release();
        $this->step('assign', $this->teacher, 'editor', 60);
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));
        $before = array_column($this->token($this->teacher)['modules']['glossary'], 'assignment');
        $this->assertSame('suspended', $this->step('suspend', $this->teacher, 'editor', 10));

        $token = $this->token($this->teacher);
        $this->assertSame(['reader'], array_column($token['modules']['glossary'], 'role'));
        $this->assertSame([['role' => 'editor', 'since' => now('Europe/Zurich')->toDateString(), 'until' => now('Europe/Zurich')->addDays(9)->toDateString()]], $token['suspended']);
        $this->assertArrayNotHasKey('suspended', $this->token($this->teacher, 'preaccesstoken'));
        $revoked = array_column(array_filter($this->state()['entries'], fn (array $e): bool => $e['effect'] === 'revoked'), 'id');
        $this->assertEmpty(array_diff($before, $revoked), 'jede Kennung im Umlauf ist entwertet');
        $this->assertNotContains($token['modules']['glossary'][0]['assignment'], $revoked);

        // auch ohne den Schalter bleibt die Rolle ausgesetzt, und die Person sieht das weiter
        config(['ident.module_roles.enabled' => false]);
        $token = $this->token($this->teacher);
        $this->assertSame(['reader'], array_column($token['modules']['glossary'], 'role'));
        $this->assertSame(['editor'], array_column($token['suspended'] ?? [], 'role'));
        config(['ident.module_roles.enabled' => true]);

        $this->travel(10)->days();
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher), 'wirkt nach dem Ende von selbst wieder');
    }

    public function test_later_lock_and_revocation_hit_the_new_identifier(): void
    {
        $this->release();
        $this->step('suspend', $this->teacher, 'editor');
        $id = $this->token($this->teacher)['modules']['glossary'][0]['assignment'];
        $assignment = RoleAssignment::query()->where('account_id', $this->teacher->id)->sole();
        $this->assertNotSame($assignment->id, $id);
        $this->assertSame((string) $assignment->created_at, (string) DB::table('assignment_token_ids')->where('token_id', $id)->value('created_at'), 'verrät nie, wann ausgesetzt wurde');
        app(RoleAssignments::class)->revoke($assignment, self::ORDER, 'test-op');
        $this->assertContains($id, array_column($this->state()['entries'], 'id'));
        $this->assertSame([], $this->token($this->teacher), 'eine Aussetzung allein ist keine Zuweisung');
    }

    public function test_person_with_only_suspended_roles_still_signs_in(): void
    {
        $this->release();
        $free = $this->person('930', $this->schuleA);
        $this->step('assign', $free, 'editor', 60);
        $this->step('suspend', $free, 'editor', 5);
        $token = $this->token($free);
        $this->assertSame([], $token['modules']['glossary']);
        $this->assertCount(1, $token['suspended']);
        $this->assertSame('resumed', $this->step('resume', $free, 'editor', null));
        $this->assertSame(['editor'], $this->roles($free));
    }

    public function test_role_given_to_a_governance_function_by_the_school_is_not_suspended_there(): void
    {
        $officer = $this->person('932', $this->schuleA);
        $this->give($officer, 'governance.data_protection_officer', $this->admin);
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, ['governance.data_protection_officer' => ['editor']], false, $this->admin, self::ORDER, 'test-op', null,
            ['roles' => ['editor'], 'granters' => ['administration.clerk'], 'task' => 'Fachbegriffe pflegen', 'confirmed' => true]));
        $this->assertSame(['editor'], $this->roles($officer));
        $this->denied(fn () => $this->step('suspend', $officer, 'editor'), 'governance');
        $this->assertSame(['editor'], $this->roles($officer));
        $this->assertSame('suspended', $this->step('suspend', $this->teacher, 'editor'));
    }

    public function test_limits_of_suspending(): void
    {
        $this->release();
        $this->denied(fn () => $this->step('suspend', $this->teacher, 'editor', 10, 'krank'), 'reason');
        $this->denied(fn () => $this->step('suspend', $this->teacher, 'editor', 91), 'until');
        $this->denied(fn () => $this->step('suspend', $this->teacher, 'lead'), 'changed');
        $this->denied(fn () => $this->step('suspend', $this->granter, 'reader'), 'self');
        $colleague = $this->person('931', $this->schuleA);
        $this->give($colleague, 'administration.clerk', $this->admin);
        $this->denied(fn () => $this->step('suspend', $colleague, 'reader'), 'person_grants');

        // länger als 30 Tage und jede weitere innert 12 Monaten bestätigt die Rechteverwaltung
        $this->assertSame('requested', $this->step('suspend', $this->teacher, 'editor', 60));
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));
        // wer den offenen Antrag bestätigen könnte, dem setzt die antragstellende Person nichts aus (VM11 d)
        $this->give($this->owner, 'pedagogy.teacher', $this->admin);
        $this->denied(fn () => $this->step('suspend', $this->owner, 'reader'), 'involved');
        app(ModuleRoles::class)->approve($this->suspension($this->teacher), $this->owner, self::ORDER, 'test-op');
        $this->assertSame(['reader'], $this->roles($this->teacher));
        $this->step('resume', $this->teacher, 'editor', null);
        $this->assertSame('requested', $this->step('suspend', $this->teacher, 'editor', 5), 'zweites Mal innert 12 Monaten');
    }

    public function test_daily_limit_is_reported_without_person(): void
    {
        config(['ident.module_roles.suspensions_per_day' => 2]);
        $this->release();
        foreach (['940', '941', '942'] as $i => $subject) {
            $person = $this->person($subject, $this->schuleA);
            $this->give($person, 'pedagogy.teacher', $this->admin);
            $i < 2 ? $this->assertSame('suspended', $this->step('suspend', $person, 'editor')) : $this->denied(fn () => $this->step('suspend', $person, 'editor'), 'limit_reached');
        }
        $this->assertDatabaseHas('access_notices', ['organization_id' => $this->schuleA->id, 'kind' => 'module_roles_limit']);
    }

    public function test_suspension_is_not_lifted_when_the_school_withdraws_the_release(): void
    {
        $this->release();
        $this->step('suspend', $this->teacher, 'editor', 20);
        $this->publish($this->draft([], []));
        app(ModuleRoleUpkeep::class)->maintain();
        $this->assertSame(['reader'], $this->roles($this->teacher));
        $this->assertSame(RoleSuspension::ACTIVE, $this->suspension($this->teacher)->state);
        app(ModuleRoles::class)->withdraw($this->suspension($this->teacher), $this->owner, self::ORDER, 'test-op');
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));
    }

    // --- Sichtung (VM13), Befehl, Fristen ---

    public function test_steps_need_sighting_by_an_independent_person(): void
    {
        $this->release();
        $free = $this->person('950', $this->schuleA);
        $this->step('assign', $free, 'editor', 100);
        $this->assertSame(1, DB::table('access_notices')->where('kind', 'module_roles')->count());
        $this->travel(31)->days();
        $this->denied(fn () => $this->step('assign', $free, 'editor', 100), 'review_pending');
        $this->denied(fn () => $this->step('suspend', $free, 'editor'), 'review_pending');
        $roles = app(ModuleRoles::class);
        $this->denied(fn () => $roles->sight($this->glossary, $this->schuleA, $this->granter, self::ORDER, 'test-op'), 'no_authority');
        $this->assertSame(1, $roles->sight($this->glossary, $this->schuleA, $this->owner, self::ORDER, 'test-op'));
        $this->assertSame('assigned', $this->step('assign', $free, 'editor', 100));
    }

    public function test_command_works_only_on_order_and_with_the_same_rules(): void
    {
        $this->release();
        $free = $this->person('951', $this->schuleA);
        $this->step('assign', $free, 'lead');
        $id = $this->assignment($free, 'lead')->id;
        $base = ['id' => $id, '--by' => $this->admin->id, '--operator' => 'test-op'];
        $this->artisan('ident:module-role', ['action' => 'approve', ...$base])->expectsOutputToContain('--order fehlt')->assertFailed();
        $this->artisan('ident:module-role', ['action' => 'approve', ...$base, '--order' => self::ORDER, '--by' => $this->granter->id])->expectsOutputToContain('genehmigende Stelle')->assertFailed();
        $this->artisan('ident:module-role', ['action' => 'approve', ...$base, '--order' => self::ORDER])->expectsOutputToContain('Bestätigt')->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'resume', ...$base, '--order' => self::ORDER])->expectsOutputToContain('revoke')->assertFailed();
        $place = ['--org' => $this->schuleA->id, '--module' => 'glossary', '--operator' => 'test-op'];
        $this->artisan('ident:module-role', ['action' => 'list', ...$place, '--order' => self::ORDER])->expectsOutputToContain($id)->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'acts', ...$place, '--order' => self::ORDER])->expectsOutputToContain('requested')->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'sight', ...$place, '--by' => $this->owner->id, '--order' => self::ORDER])->expectsOutputToContain('1 Schritte')->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'person', '--org' => $this->schuleA->id, '--account' => $free->id, '--operator' => 'test-op', '--order' => self::ORDER])
            ->expectsOutputToContain('im Modul vergeben')->doesntExpectOutputToContain($this->granter->id)->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'revoke', ...$base, '--order' => self::ORDER])->expectsOutputToContain('Entzogen')->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'maintain', '--operator' => 'planer'])->assertSuccessful();
        $this->assertSame([], $this->token($free));
    }

    public function test_configuration_command_shows_and_releases(): void
    {
        $this->artisan('ident:access-config', ['action' => 'draft', '--org' => $this->schuleA->id, '--module' => 'glossary', '--assignable' => ['editor'], '--granter' => ['administration.clerk'],
            '--assignable-task' => 'Fachbegriffe pflegen', '--assignable-confirmed' => true, '--requested-by' => $this->admin->id, '--order' => self::ORDER, '--operator' => 'test-op'])->assertSuccessful();
        $c = AccessConfiguration::query()->where('organization_id', $this->schuleA->id)->latest('version')->firstOrFail();
        $this->assertSame(['editor'], $c->assignable_release['roles'] ?? null);
        $this->publish($c);
        $this->artisan('ident:access-config', ['action' => 'show', '--org' => $this->schuleA->id, '--module' => 'glossary', '--operator' => 'test-op'])
            ->expectsOutputToContain('von der Schule freigegeben: editor; vergeben dürfen: administration.clerk')->assertSuccessful();
    }

    public function test_deleting_accounts_leaves_no_trace_of_the_person(): void
    {
        $this->release();
        $free = $this->person('952', $this->schuleA);
        $this->step('assign', $free, 'editor', 60);
        $this->step('suspend', $free, 'editor', 5);
        $free->delete();
        foreach (['module_assignments', 'role_suspensions', 'module_role_acts', 'module_role_traces'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->step('suspend', $this->teacher, 'editor', 5);
        $this->granter->delete();
        $this->assertNull($this->suspension($this->teacher)->suspended_by);
    }

    // --- Befunde der Prüfung vom 23.12.2026 ---

    /** Die Verwaltung des Moduls ist nie unter sich (VM5): Auch `org_admin` mit dem Recht zu vergeben bestätigt nichts. */
    public function test_a_granter_never_confirms_as_second_person(): void
    {
        $this->publish($this->draft(['editor', 'lead'], ['administration.clerk', 'org_admin']));
        $free = $this->person('960', $this->schuleA);
        $this->assertSame('requested', $this->step('assign', $free, 'lead'));
        $this->assertSame('requested', $this->step('suspend', $this->teacher, 'editor', 60));
        foreach ([$this->assignment($free, 'lead'), $this->suspension($this->teacher)] as $request) {
            $this->denied(fn () => app(ModuleRoles::class)->approve($request, $this->admin, self::ORDER, 'test-op'), 'not_independent');
        }
        app(ModuleRoles::class)->approve($this->assignment($free, 'lead'), $this->owner, self::ORDER, 'test-op');
        $this->assertSame(['lead'], $this->roles($free));
    }

    public function test_suspension_outlives_changes_of_module_and_manifest(): void
    {
        $this->release();
        $free = $this->person('961', $this->schuleA);
        $this->step('assign', $free, 'editor', 100);
        $this->step('suspend', $this->teacher, 'editor', 20);
        $upkeep = app(ModuleRoleUpkeep::class);

        $this->glossary->forceFill(['active' => false])->save();   // Wartung
        $upkeep->maintain();
        $this->glossary->forceFill(['active' => true])->save();
        $this->assertSame(['reader'], $this->roles($this->teacher));
        $this->assertSame(['editor'], $this->roles($free), 'die Vergabe kommt nach der Wartung wieder');

        $access = self::manifest();   // die Rolle erhält ein Recht, das nie aussetzbar wäre
        $access['abilities']['terms.edit']['approval'] = true;
        $access['abilities']['terms.edit']['step_up'] = true;
        $this->update($access);
        $upkeep->maintain();
        $this->assertSame(RoleSuspension::ACTIVE, $this->suspension($this->teacher)->state);
        $this->assertNotContains('editor', $this->roles($this->teacher));
    }

    public function test_everything_ends_when_the_module_leaves_the_school(): void
    {
        $this->release();
        $free = $this->person('962', $this->schuleA);
        $this->step('assign', $free, 'editor', 100);
        $this->step('suspend', $this->teacher, 'editor', 20);
        DB::table('module_instance_organizations')->where('organization_id', $this->schuleA->id)->delete();
        app(ModuleRoleUpkeep::class)->maintain();
        $this->assertSame('module_ended', $this->assignment($free)->end_reason);
        $this->assertSame(RoleSuspension::ACTIVE, $this->suspension($this->teacher)->state, 'eine Aussetzung endet nur mit ihrer Frist oder durch Aufheben');
    }

    public function test_switching_to_accounts_without_school_ends_the_release_at_once(): void
    {
        $this->release();
        $free = $this->person('963', $this->schuleA);
        $this->step('assign', $free, 'editor', 100);
        $this->step('suspend', $this->teacher, 'editor', 20);
        $forms = app(AccountForms::class);
        $instance = ModuleInstance::query()->where('module_id', $this->glossary->id)->firstOrFail();
        $forms->request($instance, ModuleInstance::FORM_ACCOUNT, false, $this->admin, 'test-op');
        $forms->approve($instance->refresh(), $this->owner, 'test-zwei');
        $this->glossary->refresh();
        $this->assertSame([], $this->roles($free), 'ohne Abgleich, sofort');
        $this->assertSame(['reader'], $this->roles($this->teacher));
        $this->denied(fn () => $this->step('assign', $free, 'editor', 50), 'no_right');
        $this->assertNull(AccessConfiguration::query()->where('organization_id', $this->schuleA->id)->where('state', AccessConfiguration::PUBLISHED)->firstOrFail()->assignable_release);
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'like', '%access_config.assignable_withdrawn')->where('organization_id', $this->schuleA->id)->count());
        app(ModuleRoles::class)->withdraw($this->suspension($this->teacher), $this->owner, self::ORDER, 'test-op');
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));
    }

    public function test_expired_rows_do_not_block_a_new_step(): void
    {
        $this->release();
        $free = $this->person('964', $this->schuleA);
        $this->step('assign', $free, 'editor', 5);
        $this->step('suspend', $this->teacher, 'editor', 5);
        $this->travel(6)->days();   // der Lauf alle 5 Minuten war noch nicht da
        $this->assertSame('assigned', $this->step('assign', $free, 'editor', 5));
        $this->assertSame('requested', $this->step('suspend', $this->teacher, 'editor', 5));
        $this->assertSame(1, ModuleAssignment::query()->where('account_id', $free->id)->where('end_reason', 'expired')->count());
    }

    public function test_person_with_only_suspended_roles_signs_in_even_when_granting_is_switched_off(): void
    {
        $this->release();
        $clerk = $this->person('965', $this->schuleA);
        $this->give($clerk, 'pedagogy.teacher', $this->admin);
        $this->step('suspend', $clerk, 'editor', 20);
        $this->step('suspend', $clerk, 'reader', 20);
        config(['ident.module_roles.enabled' => false]);
        $token = $this->token($clerk);
        $this->assertSame([], $token['modules']['glossary'] ?? null);
        $this->assertSame(['editor', 'reader'], array_column($token['suspended'] ?? [], 'role'));
    }

    public function test_log_keeps_decisions_five_years_and_unsighted_acts_name_nobody_after_one(): void
    {
        $this->release();
        $free = $this->person('966', $this->schuleA);
        $this->step('assign', $free, 'editor', 100);
        $this->travel(13)->months();
        app(ModuleRoleUpkeep::class)->maintain();
        $act = DB::table('module_role_acts')->sole();
        $this->assertNull($act->account_id);
        $this->assertNull($act->actor_id);
        $this->denied(fn () => $this->step('suspend', $this->teacher, 'editor'), 'review_pending');
        $this->assertSame(1, app(ModuleRoles::class)->sight($this->glossary, $this->schuleA, $this->owner, self::ORDER, 'test-op'));

        $log = fn (): int => DB::table(SecurityLog::table())->where('action', 'ident.module_role.assigned')->count();
        SecurityRetention::run();
        $this->assertSame(1, $log());
        $this->travel(48)->months();
        SecurityRetention::run();
        $this->assertSame(0, $log());
    }

    public function test_information_for_a_person_is_limited_to_the_school(): void
    {
        $this->release();
        $free = $this->person('967', $this->schuleA);
        $this->step('assign', $free, 'editor', 100);
        $base = ['action' => 'person', '--account' => $free->id, '--operator' => 'test-op', '--order' => self::ORDER];
        $this->artisan('ident:module-role', $base)->assertFailed();
        $this->artisan('ident:module-role', [...$base, '--org' => $this->schuleB->id])->doesntExpectOutputToContain('im Modul vergeben')->assertSuccessful();
        $this->artisan('ident:module-role', ['action' => 'list', '--org' => $this->schuleA->id, '--module' => 'glossary', '--operator' => 'test-op'])->expectsOutputToContain('--order fehlt')->assertFailed();
    }

    public function test_migration_can_be_rolled_back_and_repeated(): void
    {
        $migration = require database_path('migrations/2026_12_28_010000_module_roles.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('module_assignments'));
        $migration->up();
        $this->release();
        $free = $this->person('969', $this->schuleA);
        $this->assertSame('assigned', $this->step('assign', $free, 'editor'));
    }

    public function test_requests_expire_even_while_the_module_is_switched_off(): void
    {
        $this->release();
        $free = $this->person('968', $this->schuleA);
        $this->step('assign', $free, 'lead', 200);
        $this->glossary->forceFill(['active' => false])->save();
        $this->travel(91)->days();
        app(ModuleRoleUpkeep::class)->maintain();
        $this->assertSame('request_expired', $this->assignment($free, 'lead')->end_reason);
    }

    public function test_suspending_has_its_own_switch_and_running_suspensions_stay(): void
    {
        $this->release();
        $this->step('suspend', $this->teacher, 'editor', 5);
        config(['ident.module_roles.suspending' => false]);
        try {
            $this->step('suspend', $this->teacher, 'reader', 5);
            $this->fail('Aussetzen ist abgeschaltet.');
        } catch (ModuleRoleRefused $e) {
            $this->assertSame('suspending_off', $e->cause);
        }
        $this->assertSame(['reader'], $this->roles($this->teacher));
        $this->step('resume', $this->teacher, 'editor');
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));
    }

    public function test_suspended_roles_never_reach_someone_acting_for_the_person(): void
    {
        $this->release();
        $this->step('suspend', $this->teacher, 'editor', 5);
        $this->assertSame(['editor'], array_column($this->token($this->teacher)['suspended'], 'role'));
        $claims = self::appended($this->claims(['function' => 'function/preuserinfo', 'actor' => ['user_id' => '902'], 'user' => ['id' => $this->teacher->subject],
            'application' => ['client_id' => 'client-glossary']])->assertOk());
        $this->assertArrayNotHasKey('suspended', $claims['eduksx_roles']);
    }

    public function test_information_names_the_trace_of_this_school_only(): void
    {
        $this->release();
        $this->step('suspend', $this->teacher, 'editor', 5);
        DB::table('module_role_traces')->insert(['account_id' => $this->teacher->id, 'kind' => 'granted', 'school' => str_repeat('a', 64), 'fingerprint' => str_repeat('b', 64), 'noted_on' => now()->toDateString()]);
        $this->artisan('ident:module-role', ['action' => 'person', '--org' => $this->schuleA->id, '--account' => $this->teacher->id, '--order' => self::ORDER, '--operator' => 'test-op'])
            ->expectsOutputToContain('Rolle ausgesetzt')->doesntExpectOutputToContain('Rolle im Modul erhalten')->assertSuccessful();
    }

    public function test_origin_of_a_role_granted_in_the_module(): void
    {
        $this->release();
        $this->step('assign', $this->teacher, 'lead', 30);
        app(ModuleRoles::class)->approve($this->assignment($this->teacher, 'lead'), $this->owner, self::ORDER, 'test-op');
        $row = $this->assignment($this->teacher, 'lead');
        $token = $this->moduleInstance('module-roles-origin', 'ident:access.assignments', $this->schuleA);
        $get = fn (string $id): TestResponse => $this->getJson("/api/v1/access/assignments/{$id}?organization_id={$this->schuleA->id}", ['Authorization' => "Bearer {$token}"]);
        $origin = $get($row->token_id)->assertOk()->json();
        $this->assertMatchesSpec($origin, 'access-assignment');
        $this->assertSame(['module', 'active', [['role' => 'lead', 'inherited' => false]]], [$origin['origin'], $origin['state'], $origin['entries']]);
        foreach (['function_role', 'approval'] as $never) {
            $this->assertArrayNotHasKey($never, $origin);
        }
        foreach ([$this->granter->id, $this->owner->id, self::ORDER] as $never) {
            $this->assertStringNotContainsString($never, (string) json_encode($origin));
        }

        config(['ident.module_roles.enabled' => false]);
        $get($row->token_id)->assertNotFound();
        config(['ident.module_roles.enabled' => true]);
        $get($row->id)->assertNotFound();   // nur die Kennung aus dem Token

        $this->step('revoke', $this->teacher, 'lead');
        $ended = $get($row->token_id)->assertOk()->json();
        $this->assertMatchesSpec($ended, 'access-assignment');
        $this->assertSame('revoked', $ended['state']);
        $this->assertEqualsCanonicalizing(['organization_id', 'module', 'assignment', 'state', 'ended_at'], array_keys($ended), 'nie Person oder Rolle (IA16)');
        $this->travel(31)->days();
        $get($row->token_id)->assertNotFound();
    }

    public function test_module_appears_among_the_own_modules_with_a_role_granted_there(): void
    {
        $this->release();
        $person = $this->person('971', $this->schuleA);
        $membership = Membership::query()->where('account_id', $person->id)->firstOrFail();
        $keys = fn (): array => array_map(fn (array $m): string => $m['module']->module_key, app(MemberModules::class)->of($person, $membership));
        $this->assertSame([], $keys());
        $this->step('assign', $person, 'editor', 10);
        $this->assertSame(['glossary'], $keys());
        $this->step('suspend', $person, 'editor', 5);
        $this->assertSame(['glossary'], $keys(), 'verrät keine Aussetzung');
        $this->travel(11)->days();
        $this->assertSame([], $keys(), 'abgelaufen');
    }

    public function test_origin_never_tells_of_a_suspension(): void
    {
        $this->release();
        $person = $this->person('961', $this->schuleA);
        $this->step('assign', $person, 'editor', 30);
        $before = $this->assignment($person)->token_id;
        $token = $this->moduleInstance('module-roles-origin', 'ident:access.assignments', $this->schuleA);
        $get = fn (string $id): TestResponse => $this->getJson("/api/v1/access/assignments/{$id}?organization_id={$this->schuleA->id}", ['Authorization' => "Bearer {$token}"]);
        $get($before)->assertOk();
        $this->step('suspend', $person, 'editor', 5);
        $unknown = $get('0193a1b2-0000-7000-8000-0000000000ff')->assertNotFound()->json('detail');
        foreach ([$before, $this->assignment($person)->token_id] as $id) {
            $this->assertSame($unknown, $get($id)->assertNotFound()->json('detail'));
        }
        $this->step('resume', $person, 'editor');
        $get($this->assignment($person)->token_id)->assertOk();
        $this->travel(31)->days();
        $this->assertSame('expired', $get($this->assignment($person)->token_id)->assertOk()->json('state'));
    }
}
