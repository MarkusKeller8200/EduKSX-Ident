<?php

namespace Tests\Feature;

use App\Access\AccessChanges;
use App\Access\AccessRegister;
use App\Access\AccountAccess;
use App\Access\RoleAssignments;
use App\Accounts\AccountErasure;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\RoleAssignment;
use App\Zitadel\SignatureVerifier;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessResolver;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Etappe 3 (#36): Register der Rechte, Vergabe mit zweiter Person, Claim Version 2, Sperr- und Versionsdienst.
 * Nur erfundene Daten.
 */
final class RoleAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example';

    private Organization $schuleA;

    private Organization $schuleB;

    private ConnectedModule $glossary;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.issuer' => self::ISSUER, 'ident.signing_keys' => ['claims' => 'k-claims', 'intent' => 'k-intent', 'events' => 'k-events']]);
        $this->schuleA = Organization::query()->create(['name' => 'Schule Rollen A']);
        $this->schuleB = Organization::query()->create(['name' => 'Schule Rollen B']);
        $this->glossary = $this->connectModule('glossary', ['reader'], ['ident.access.changed']);
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => self::access()], 'oidc_client_id' => 'client-glossary'])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, (string) $register->pending($this->glossary)[0]->fingerprint, 'test-op'));
    }

    /** @param  array<string, mixed>  $override */
    private static function ability(array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'class'],
            'label' => 'Begriffe lesen',
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function access(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'terms.read' => self::ability(),
                'terms.export_sensitive' => self::ability(['inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                    'sensitive' => true, 'approval' => true, 'step_up' => true, 'expiry_required' => true,
                    'scope_types' => ['organization'], 'label' => 'Besonders schützenswerte Begriffe exportieren']),
            ],
            'roles' => ['reader' => ['terms.read'], 'exporter' => ['terms.export_sensitive']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'administration.clerk' => ['exporter'], 'org_admin' => ['reader']],
        ];
    }

    private function person(string $subject, Organization ...$organizations): Account
    {
        $account = Account::query()->create(['issuer' => self::ISSUER, 'subject' => $subject]);
        foreach ($organizations as $organization) {
            Membership::query()->create(['account_id' => $account->id, 'organization_id' => $organization->id,
                'status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'manual']);
        }

        return $account;
    }

    /** @param  array<string, string>|null  $scopes */
    private function grant(Account $account, string $role, Account $by, ?array $scopes = null, ?Organization $organization = null, ?DateTimeImmutable $until = null): RoleAssignment
    {
        $organization ??= $this->schuleA;

        return app(RoleAssignments::class)->request($organization, $account, $role, $scopes ?? ['organization' => (string) $organization->id],
            new DateTimeImmutable('-1 hour'), $until, null, $by, 'SCH-2026-1', 'test-op');
    }

    private function moduleInstance(string $name, string $scope, Organization ...$organizations): string
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => [$scope], '--organization' => array_map(fn (Organization $o) => $o->name, $organizations)])->assertSuccessful();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), ModuleInstance::query()->where('name', $name)->sole(), 'test')['plain'];
    }

    /** @param  array<string, mixed>  $body */
    private function claims(array $body): TestResponse
    {
        $json = (string) json_encode($body);

        return $this->call('POST', '/api/v1/zitadel/claims', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, 'k-claims', time() - (++$this->sequence)),
        ], $json);
    }

    /** @return array<string, mixed> */
    private static function appended(TestResponse $response): array
    {
        $out = [];
        foreach ((array) $response->json('append_claims') as $claim) {
            $out[$claim['key']] = $claim['value'];
        }

        return $out;
    }

    public function test_a_new_manifest_waits_for_approval(): void
    {
        $changed = self::access();
        $changed['function_roles']['pedagogy.class_teacher'] = ['reader'];
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $changed]])->save();
        $register = app(AccessRegister::class);
        $before = $register->configurationVersion($this->glossary);

        $this->assertSame([], $register->record($this->glossary));

        $this->assertCount(1, $register->pending($this->glossary));
        $this->assertSame($before, $register->configurationVersion($this->glossary), 'E74: ein Update gibt nie von selbst frei');
        $broken = self::access();
        unset($broken['abilities']['terms.read']['label']);
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $broken]])->save();
        $this->assertNotSame([], $register->record($this->glossary));
    }

    public function test_a_normal_assignment_is_effective_and_a_sensitive_one_needs_a_second_person(): void
    {
        $admin = $this->person('100', $this->schuleA);
        $second = $this->person('101', $this->schuleA);
        $teacher = $this->person('102', $this->schuleA);

        $normal = $this->grant($teacher, 'pedagogy.teacher', $admin);
        $sensitive = $this->grant($teacher, 'administration.clerk', $admin);
        $this->assertSame(RoleAssignment::ACTIVE, $normal->state);
        $this->assertSame(RoleAssignment::REQUESTED, $sensitive->state);

        $assignments = app(RoleAssignments::class);
        foreach ([$admin, $teacher] as $notIndependent) {
            try {
                $assignments->approve($sensitive, $notIndependent, 'SCH-2026-1', 'test-op');
                $this->fail('Genehmigung durch nicht unabhängige Person');
            } catch (ProblemException $e) {
                $this->assertSame(422, $e->status);
            }
        }
        $this->assertSame(RoleAssignment::ACTIVE, $assignments->approve($sensitive, $second, 'SCH-2026-1', 'test-op')->state);
        $this->assertSame($second->id, $sensitive->approved_by);
    }

    public function test_own_assignment_needs_a_second_person(): void
    {
        $admin = $this->person('110', $this->schuleA);

        $this->assertSame(RoleAssignment::REQUESTED, $this->grant($admin, 'pedagogy.teacher', $admin)->state);
    }

    public function test_pupil_and_relation_scopes_and_foreign_organization_scope_are_rejected(): void
    {
        $admin = $this->person('120', $this->schuleA);
        $teacher = $this->person('121', $this->schuleA);
        foreach ([['pupil' => 'p-1'], ['relation' => 'r-1'], ['organization' => (string) $this->schuleB->id], []] as $scopes) {
            try {
                $this->grant($teacher, 'pedagogy.teacher', $admin, $scopes);
                $this->fail('Geltungsbereich angenommen: '.json_encode($scopes));
            } catch (ProblemException $e) {
                $this->assertSame('invalid_assignment', $e->problemCode);
            }
        }
        $this->assertSame(0, RoleAssignment::query()->count());
    }

    public function test_a_member_of_another_organization_gets_nothing(): void
    {
        $admin = $this->person('130', $this->schuleA);
        $outsider = $this->person('131', $this->schuleB);

        $this->expectException(ProblemException::class);
        $this->grant($outsider, 'pedagogy.teacher', $admin);
    }

    public function test_hold_right_always_needs_a_second_person_and_never_goes_to_org_admin(): void
    {
        $admin = $this->person('140', $this->schuleA);
        $officer = $this->person('141', $this->schuleA);

        $this->assertSame(RoleAssignment::REQUESTED, $this->grant($officer, 'governance.security_officer', $admin)->state, 'HI4');
        $this->assertSame(RoleAssignment::ACTIVE, $this->grant($officer, 'pedagogy.teacher', $admin)->state);
    }

    public function test_the_last_org_admin_can_be_suspended_but_not_revoked(): void
    {
        $by = $this->person('150', $this->schuleA);
        $admin = $this->person('151', $this->schuleA);
        $assignment = $this->grant($admin, 'org_admin', $by);
        $assignments = app(RoleAssignments::class);

        try {
            $assignments->revoke($assignment, 'SCH-2026-2', 'test-op');
            $this->fail('Letzter Organisations-Admin entzogen');
        } catch (ProblemException $e) {
            $this->assertStringContainsString('E69', $e->getMessage());
        }
        $this->assertSame(RoleAssignment::SUSPENDED, $assignments->suspend($assignment, 'SCH-2026-2', 'test-op')->state);
    }

    public function test_suspension_reaches_only_the_affected_module_with_the_next_security_version(): void
    {
        $other = $this->connectModule('codex', ['reader'], ['ident.access.changed']);
        $by = $this->person('160', $this->schuleA);
        $teacher = $this->person('161', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);

        app(RoleAssignments::class)->suspend($assignment, 'SCH-2026-3', 'test-op');
        app(RoleAssignments::class)->resume($assignment, 'SCH-2026-3', 'test-op');

        $events = OutboxEvent::query()->where('type', 'ident.access.changed')->orderBy('created_at')->get();
        $this->assertCount(2, $events);
        $data = array_map(fn (OutboxEvent $e) => json_decode((string) $e->payload, true)['data'], $events->all());
        $this->assertSame([1, 2], array_column($data, 'security_version'));
        $this->assertSame(['locked', 'unlocked'], array_map(fn (array $d) => $d['changes'][0]['effect'], $data));
        $this->assertSame(strtolower((string) $assignment->id), $data[0]['changes'][0]['id']);
        foreach ($data as $d) {
            $this->assertSame('glossary', $d['module']);
            $this->assertStringNotContainsString('pedagogy', (string) json_encode($d), 'keine Rolle der Person im Ereignis (A10)');
        }
        $this->assertSame(0, DB::table('event_deliveries')->where('module_id', $other->id)->count());
    }

    public function test_claim_v2_holds_one_module_and_one_organization_and_passes_the_core(): void
    {
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA, $this->schuleB);
        $by = $this->person('170', $this->schuleA, $this->schuleB);
        $teacher = $this->person('171', $this->schuleA, $this->schuleB);
        $inA = $this->grant($teacher, 'pedagogy.teacher', $by, ['class' => 'class-3a'], null, new DateTimeImmutable('2027-08-01T00:00:00Z'));
        $this->grant($teacher, 'pedagogy.teacher', $by, null, $this->schuleB);
        $body = ['user' => ['id' => '171'], 'application' => ['client_id' => 'client-glossary']];

        $without = self::appended($this->claims($body)->assertOk());
        $this->assertArrayNotHasKey('eduksx_roles', $without, 'zwei Organisationen, keine angefordert: verweigern statt raten');
        $this->assertCount(2, $without['eduksx_orgs']);
        $this->assertArrayNotHasKey('role', $without['eduksx_orgs'][0], 'A8');

        $claims = self::appended($this->claims([...$body, 'scopes' => ['openid', 'urn:eduksx:org:'.$this->schuleA->id]])->assertOk());
        $roles = $claims['eduksx_roles'];
        $this->assertSame(strtolower((string) $this->schuleA->id), $roles['organization_id']);
        $this->assertSame(['glossary'], array_keys($roles['modules']));
        $this->assertSame([['role' => 'reader', 'scopes' => ['class' => 'class-3a'], 'inherited' => false,
            'assignment' => strtolower((string) $inA->id), 'source_role' => 'pedagogy.teacher', 'valid_until' => '2027-08-01T00:00:00Z']],
            $roles['modules']['glossary']);

        $now = new DateTimeImmutable('now');
        $token = ['iss' => self::ISSUER, 'sub' => '171', 'aud' => 'glossary', 'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 300, ...$claims];
        $this->assertSame([], Schemas::errors('oidc-claims', $token, 'v2'));
        $read = RoleClaim::read($token, 'glossary', (string) $this->schuleA->id, 'glossary', $now);
        // R44: dieselbe Entscheidung wie im lokalen Betrieb über denselben Baustein
        $decision = AccessResolver::decide(self::access(), $read->entriesAt($now),
            new AccessRequest('terms.read', strtolower((string) $this->schuleA->id), ['class' => ['class-3a']]), 'person', false, false);
        $this->assertTrue($decision->allowed);
    }

    public function test_module_without_manifest_or_unknown_client_keeps_claim_v1(): void
    {
        $teacher = $this->person('180', $this->schuleA);
        $claims = self::appended($this->claims(['user' => ['id' => '180'], 'application' => ['client_id' => 'client-anderes']])->assertOk());

        $this->assertIsArray($claims['eduksx_orgs']);
        $this->assertSame('member', $claims['eduksx_orgs'][0]['role']);
        $this->assertSame((string) $teacher->subject, '180');
    }

    public function test_requested_and_expired_assignments_never_reach_the_token(): void
    {
        $this->moduleInstance('glossary-b', 'ident:access.state', $this->schuleA);
        $by = $this->person('190', $this->schuleA);
        $teacher = $this->person('191', $this->schuleA);
        $this->grant($teacher, 'administration.clerk', $by);   // sensibel: Antrag
        $this->grant($teacher, 'pedagogy.teacher', $by, null, null, new DateTimeImmutable('+1 hour'));

        $claims = self::appended($this->claims(['user' => ['id' => '191'], 'application' => ['client_id' => 'client-glossary']])->assertOk());
        $this->assertSame(['reader'], array_column($claims['eduksx_roles']['modules']['glossary'], 'role'));
        $this->assertArrayHasKey('valid_until', $claims['eduksx_roles']['modules']['glossary'][0]);

        Carbon::setTestNow(Carbon::now()->addHours(2));
        $later = self::appended($this->claims(['user' => ['id' => '191'], 'application' => ['client_id' => 'client-glossary']])->assertOk());
        Carbon::setTestNow();
        $this->assertSame([], $later['eduksx_roles']['modules']['glossary'], 'endet exakt zum Ablauf');
    }

    public function test_access_state_is_scoped_to_the_instance_and_follows_since(): void
    {
        $token = $this->moduleInstance('glossary-c', 'ident:access.state', $this->schuleA);
        $by = $this->person('200', $this->schuleA);
        $teacher = $this->person('201', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        app(RoleAssignments::class)->suspend($assignment, 'SCH-2026-4', 'test-op');
        $headers = ['Authorization' => "Bearer {$token}"];

        $full = $this->getJson('/api/v1/access/state?organization_id='.$this->schuleA->id, $headers)->assertOk()->json();
        $this->assertSame([], Schemas::errors('access-state', $full, 'v2'));
        $this->assertTrue($full['complete']);
        $this->assertSame(1, $full['security_version']);
        $this->assertSame([['kind' => 'assignment', 'effect' => 'locked', 'id' => strtolower((string) $assignment->id)]],
            array_map(fn (array $e) => array_intersect_key($e, array_flip(['kind', 'effect', 'id'])), $full['entries']));

        $since = $this->getJson('/api/v1/access/state?since=1&organization_id='.$this->schuleA->id, $headers)->assertOk()->json();
        $this->assertFalse($since['complete']);
        $this->assertSame([], $since['entries']);
        $this->assertSame([], Schemas::errors('access-state', $since, 'v2'));

        $foreign = $this->getJson('/api/v1/access/state?organization_id='.$this->schuleB->id, $headers)->assertNotFound()->json();
        $unknown = $this->getJson('/api/v1/access/state?organization_id=0193a1b2-0000-7000-8000-00000000dead', $headers)->assertNotFound()->json();
        unset($foreign['request_id'], $unknown['request_id']);
        $this->assertSame($foreign, $unknown, 'fremd und unbekannt nicht unterscheidbar (A10)');
        $this->getJson('/api/v1/access/state?organization_id='.$this->schuleA->id)->assertUnauthorized();
        $other = $this->moduleInstance('glossary-d', 'ident:accounts.status', $this->schuleA);
        $this->getJson('/api/v1/access/state?organization_id='.$this->schuleA->id, ['Authorization' => "Bearer {$other}"])->assertForbidden();
    }

    public function test_pruning_removes_lifted_locks_and_forces_a_complete_state(): void
    {
        $by = $this->person('210', $this->schuleA);
        $teacher = $this->person('211', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        $assignments = app(RoleAssignments::class);
        $assignments->suspend($assignment, 'SCH-2026-5', 'test-op');
        $assignments->resume($assignment, 'SCH-2026-5', 'test-op');

        $changes = app(AccessChanges::class);
        $this->assertSame(0, $changes->prune());
        $this->assertSame(2, $changes->prune(Carbon::now()->addMinutes(7)));
        $state = $changes->state((string) $this->schuleA->id, 'glossary', 1);
        $this->assertTrue($state['complete'], 'Verlauf vor der Untergrenze: vollständiger Stand');
        $this->assertSame([], $state['entries']);
    }

    public function test_erasing_an_account_removes_its_assignments_and_revokes_it_in_the_modules(): void
    {
        $by = $this->person('220', $this->schuleA);
        $teacher = $this->person('221', $this->schuleA);
        $this->grant($teacher, 'pedagogy.teacher', $by);
        $requested = $this->grant($by, 'pedagogy.teacher', $teacher);   // `teacher` hat diesen Antrag gestellt

        DB::transaction(fn () => app(AccountErasure::class)->erase($teacher, 'test'));

        $this->assertSame(0, RoleAssignment::query()->where('account_id', $teacher->id)->count(), 'A2');
        $this->assertNull($requested->fresh()?->requested_by, 'Bezug als Handelnde geleert');
        $revoked = DB::table('access_changes')->where('kind', 'account')->where('effect', 'revoked')->sole();
        $this->assertSame('221', $revoked->ref);
        $this->assertSame(1, app(AccessChanges::class)->prune(Carbon::now()->addMinutes(7)), 'sub fällt nach Tokenablauf aus dem Verlauf (A11)');
    }

    public function test_command_requires_order_reference_and_records_the_operator(): void
    {
        $by = $this->person('230', $this->schuleA);
        $teacher = $this->person('231', $this->schuleA);
        $args = ['action' => 'request', '--org' => $this->schuleA->id, '--account' => $teacher->id, '--role' => 'pedagogy.teacher',
            '--scope' => ['organization:'.$this->schuleA->id], '--requested-by' => $by->id, '--operator' => 'test-op'];

        $this->artisan('ident:assign', $args)->assertFailed();
        $this->artisan('ident:assign', [...$args, '--order' => 'SCH-2026-9'])->assertSuccessful();

        $assignment = RoleAssignment::query()->sole();
        $this->assertSame(['test-op', 'SCH-2026-9', RoleAssignment::ACTIVE], [$assignment->operator, $assignment->order_reference, $assignment->state]);
    }

    public function test_a_manifest_giving_org_admin_a_special_right_is_never_approved(): void
    {
        $access = self::access();
        $access['abilities']['terms.restrict_processing'] = self::ability(['inheritable' => false, 'delegable' => false,
            'protection' => 'privileged', 'approval' => true, 'step_up' => true, 'expiry_required' => true,
            'scope_types' => ['organization'], 'label' => 'Bearbeitung einschränken']);
        $access['roles']['restrictor'] = ['terms.restrict_processing'];
        $access['function_roles']['org_admin'] = ['reader', 'restrictor'];
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        $register = app(AccessRegister::class);

        // der Baustein des Core weist das schon beim Einlesen ab (E84 f) …
        $this->assertNotSame([], $register->record($this->glossary));
        // … und die Freigabe prüft es noch einmal, falls eine solche Fassung doch im Register steht (B1)
        $forged = ModuleAccessManifest::query()->create(['module_id' => $this->glossary->id,
            'fingerprint' => str_repeat('f', 64), 'access' => $access]);
        try {
            $register->approve($this->glossary, $forged->fingerprint, 'test-op');
            $this->fail('Fassung mit Sonderrecht für org_admin freigegeben');
        } catch (ProblemException $e) {
            $this->assertStringContainsString('org_admin', $e->getMessage());
        }
        $this->assertNull($forged->fresh()?->approved_at);
        $this->artisan('ident:module', ['action' => 'approve-access', 'module' => 'glossary', '--fingerprint' => $forged->fingerprint, '--operator' => 'test-op'])->assertFailed();
    }

    public function test_basis_is_only_a_reference(): void
    {
        $by = $this->person('240', $this->schuleA);
        $teacher = $this->person('241', $this->schuleA);
        $assignments = app(RoleAssignments::class);
        $args = [$this->schuleA, $teacher, 'pedagogy.teacher', ['organization' => (string) $this->schuleA->id], new DateTimeImmutable('-1 hour'), null];

        $this->expectExceptionMessage('Referenz');
        $assignments->request(...[...$args, 'Weil Frau Muster krank ist', $by, 'SCH-2026-10', 'test-op']);
    }

    public function test_a_suspended_last_org_admin_cannot_be_revoked_either(): void
    {
        $by = $this->person('250', $this->schuleA);
        $admin = $this->person('251', $this->schuleA);
        $second = $this->person('252', $this->schuleA);
        $assignments = app(RoleAssignments::class);
        $first = $this->grant($admin, 'org_admin', $by);
        $assignments->suspend($first, 'SCH-2026-11', 'test-op');

        try {
            $assignments->revoke($first, 'SCH-2026-11', 'test-op');
            $this->fail('gesperrter letzter Organisations-Admin entzogen');
        } catch (ProblemException $e) {
            $this->assertStringContainsString('E69', $e->getMessage());
        }
        $other = $this->grant($second, 'org_admin', $by);
        $this->assertSame(RoleAssignment::REVOKED, $assignments->revoke($first->fresh() ?? $first, 'SCH-2026-11', 'test-op')->state);
        $this->expectExceptionMessage('E69');
        $assignments->revoke($other, 'SCH-2026-11', 'test-op');
    }

    public function test_approval_checks_the_beneficiary_again(): void
    {
        $by = $this->person('260', $this->schuleA);
        $approver = $this->person('261', $this->schuleA);
        $clerk = $this->person('262', $this->schuleA);
        $requested = $this->grant($clerk, 'administration.clerk', $by, null, null, new DateTimeImmutable('+30 days'));
        $this->assertSame(RoleAssignment::REQUESTED, $requested->state);
        Membership::query()->where('account_id', $clerk->id)->update(['status' => Membership::REJECTED]);

        $this->expectExceptionMessage('Das Konto hat keine bestätigte Zugehörigkeit');
        app(RoleAssignments::class)->approve($requested, $approver, 'SCH-2026-12', 'test-op');
    }

    public function test_ending_a_membership_ends_its_assignments_and_reports_them(): void
    {
        $by = $this->person('270', $this->schuleA);
        $teacher = $this->person('271', $this->schuleA);
        $active = $this->grant($teacher, 'pedagogy.teacher', $by);
        $requested = $this->grant($teacher, 'administration.clerk', $by, null, null, new DateTimeImmutable('+30 days'));
        $membership = Membership::query()->where('account_id', $teacher->id)->sole();

        app(Memberships::class)->revoke($membership, null);

        $this->assertSame(RoleAssignment::REVOKED, $active->fresh()?->state, 'B4');
        $this->assertSame(RoleAssignment::REJECTED, $requested->fresh()?->state);
        $this->assertNotNull($active->fresh()?->ended_at);
        $this->assertSame(1, DB::table('access_changes')->where('kind', 'assignment')->where('effect', 'revoked')
            ->where('ref', strtolower((string) $active->id))->count());
    }

    public function test_erasure_also_lifts_a_lock_without_assignments(): void
    {
        $by = $this->person('280', $this->schuleA);
        $teacher = $this->person('281', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        $access = app(AccountAccess::class);
        DB::transaction(fn () => $access->lock($teacher, 'deactivated'));
        app(RoleAssignments::class)->revoke($assignment, 'SCH-2026-13', 'test-op');

        DB::transaction(fn () => app(AccountErasure::class)->erase($teacher, 'test'));

        $this->assertSame('revoked', DB::table('access_changes')->where('kind', 'account')->where('ref', '281')
            ->orderByDesc('security_version')->value('effect'), 'B2');
        app(AccessChanges::class)->prune(Carbon::now()->addMinutes(7));
        $this->assertSame(0, DB::table('access_changes')->where('ref', '281')->count(), 'kein sub bleibt im Verlauf');
    }

    public function test_end_of_password_lock_does_not_unlock_a_deactivated_account(): void
    {
        $by = $this->person('290', $this->schuleA);
        $teacher = $this->person('291', $this->schuleA);
        $this->grant($teacher, 'pedagogy.teacher', $by);
        $send = function (string $type): void {
            $json = (string) json_encode(['event_type' => $type, 'aggregateID' => '291']);
            $this->call('POST', '/api/v1/zitadel/events', [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, 'k-events', time() - (++$this->sequence))], $json)->assertNoContent();
        };
        $last = fn () => DB::table('access_changes')->where('kind', 'account')->where('ref', '291')->orderByDesc('security_version')->value('effect');

        $send('user.deactivated');
        $send('user.locked');
        $this->assertSame('locked', $last());
        $send('user.unlocked');
        $this->assertSame('locked', $last(), 'noch deaktiviert');
        $send('user.reactivated');
        $this->assertSame('unlocked', $last());
        $this->assertSame(['locked', 'unlocked'], DB::table('access_changes')->where('ref', '291')->orderBy('security_version')->pluck('effect')->all(),
            'eine zweite Ursache meldet keine neue Sperre');
    }

    public function test_truncated_delta_reports_the_version_of_its_last_entry_and_a_too_large_complete_state_fails(): void
    {
        $org = strtolower((string) $this->schuleA->id);
        $rows = [];
        for ($v = 1; $v <= AccessChanges::MAX_ENTRIES + 5; $v++) {
            $rows[] = ['organization_id' => $org, 'module' => 'glossary', 'security_version' => $v, 'kind' => 'account',
                'effect' => 'locked', 'ref' => "sub-{$v}", 'effective_at' => Carbon::now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('access_changes')->insert($chunk);
        }
        DB::table('access_versions')->insert(['organization_id' => $org, 'module' => 'glossary',
            'security_version' => AccessChanges::MAX_ENTRIES + 5, 'floor_version' => 0, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $changes = app(AccessChanges::class);

        $delta = $changes->state($org, 'glossary', 2);
        $this->assertCount(AccessChanges::MAX_ENTRIES, $delta['entries']);
        $this->assertSame(AccessChanges::MAX_ENTRIES + 2, $delta['security_version'], 'Core holt ab hier weiter ab');
        $this->assertFalse($delta['complete']);
        $rest = $changes->state($org, 'glossary', $delta['security_version']);
        $this->assertSame([AccessChanges::MAX_ENTRIES + 3, AccessChanges::MAX_ENTRIES + 4, AccessChanges::MAX_ENTRIES + 5],
            array_column($rest['entries'], 'security_version'));

        $this->expectException(ProblemException::class);
        $changes->state($org, 'glossary', null);
    }

    public function test_requests_without_decision_expire(): void
    {
        $by = $this->person('300', $this->schuleA);
        $clerk = $this->person('301', $this->schuleA);
        $requested = $this->grant($clerk, 'administration.clerk', $by, null, null, new DateTimeImmutable('+300 days'));

        app(RoleAssignments::class)->purge(Carbon::now()->addDays(RoleAssignments::REQUEST_DAYS + 1));

        $this->assertSame(RoleAssignment::REJECTED, $requested->fresh()?->state, 'H1');
    }

    public function test_an_assignment_ends_exactly_at_valid_until(): void
    {
        $by = $this->person('310', $this->schuleA);
        $teacher = $this->person('311', $this->schuleA);
        $until = new DateTimeImmutable('+2 hours');
        $this->grant($teacher, 'pedagogy.teacher', $by, null, null, $until);
        $assignments = app(RoleAssignments::class);

        $this->assertCount(1, $assignments->effective($teacher, (string) $this->schuleA->id, $until->modify('-1 second')));
        $this->assertCount(0, $assignments->effective($teacher, (string) $this->schuleA->id, $until));
    }

    public function test_list_needs_uuid_and_operator(): void
    {
        $this->artisan('ident:assign', ['action' => 'list', '--operator' => 'test-op'])->assertFailed();
        $this->artisan('ident:assign', ['action' => 'list', '--org' => $this->schuleA->id, '--operator' => 'test-op'])->assertSuccessful();
        $this->artisan('ident:assign', ['action' => 'approve', 'assignment' => 'kein-uuid', '--approved-by' => 'x', '--order' => 'SCH-1', '--operator' => 'test-op'])
            ->expectsOutputToContain('nicht gefunden')->assertFailed();
    }

    public function test_a_foreign_requested_organization_or_an_inactive_module_gives_no_roles(): void
    {
        $this->moduleInstance('glossary-e', 'ident:access.state', $this->schuleA, $this->schuleB);
        $by = $this->person('320', $this->schuleA);
        $teacher = $this->person('321', $this->schuleA);
        $this->grant($teacher, 'pedagogy.teacher', $by);
        $body = ['user' => ['id' => '321'], 'application' => ['client_id' => 'client-glossary']];

        $foreign = self::appended($this->claims([...$body, 'scopes' => ['urn:eduksx:org:'.$this->schuleB->id]])->assertOk());
        $this->assertArrayNotHasKey('eduksx_roles', $foreign, 'fremde Organisation angefordert');
        $this->assertArrayHasKey('eduksx_roles', self::appended($this->claims($body)->assertOk()), 'eine Organisation: eindeutig');

        $this->glossary->forceFill(['active' => false])->save();
        $inactive = self::appended($this->claims($body)->assertOk());
        $this->assertSame([], $inactive['eduksx_orgs'], 'H2');
    }

    public function test_migration_gives_confirmed_admins_org_admin(): void
    {
        $admin = $this->person('330', $this->schuleA);
        Membership::query()->where('account_id', $admin->id)->update(['org_role' => 'admin']);
        DB::table('role_assignments')->delete();
        $migration = require database_path('migrations/2026_12_18_170000_role_assignments.php');
        $notices = require database_path('migrations/2026_12_18_220000_access_notices.php');   // verweist auf role_assignments
        DB::table('account_locks')->delete();
        $notices->down();
        $migration->down();
        $migration->up();
        $notices->up();

        $assignment = RoleAssignment::query()->sole();
        $this->assertSame(['org_admin', RoleAssignment::ACTIVE, ['organization' => strtolower((string) $this->schuleA->id)]],
            [$assignment->function_role, $assignment->state, $assignment->scopes]);
    }
}
