<?php

namespace Tests\Feature;

use App\Access\AccessChanges;
use App\Access\AccessRegister;
use App\Access\RoleAssignments;
use App\Accounts\AccountErasure;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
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
}
