<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\AccountAccess;
use App\Access\RoleAssignments;
use App\Access\Staffing;
use App\Accounts\RegisterGuard;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Besetzung als Stufe (#102, #95; KONZEPT-IDENT IA8, Auflagen C1–C4, C10). Nur erfundene Daten.
 */
final class AccessStaffingTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example';

    private const NONCE = 'AbCdEfGhIjKlMnOpQrStUvWxYz012345';

    private Organization $schuleA;

    private Organization $schuleB;

    private ConnectedModule $glossary;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.issuer' => self::ISSUER]);
        $this->schuleA = Organization::query()->create(['name' => 'Schule Besetzung A']);
        $this->schuleB = Organization::query()->create(['name' => 'Schule Besetzung B']);
        $this->glossary = $this->connectModule('glossary', ['reader'], ['ident.access.changed']);
        $this->approveManifest(self::access());
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'glossary-s', '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => ['ident:access.staffing'], '--organization' => [$this->schuleA->name]])->assertSuccessful();
        $this->token = app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'),
            ModuleInstance::query()->where('name', 'glossary-s')->sole(), 'test')['plain'];
    }

    /** @param  array<string, mixed>  $access */
    private function approveManifest(array $access): void
    {
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        $register = app(AccessRegister::class);
        $register->record($this->glossary);
        $this->assertTrue($register->approve($this->glossary, (string) $register->pending($this->glossary)[0]->fingerprint, 'test-op'));
    }

    /** @return array<string, mixed> */
    private static function access(bool $withRestrictor = true): array
    {
        $ability = [
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'class'],
            'label' => 'Begriffe lesen',
        ];

        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'terms.read' => $ability,
                'terms.restrict_processing' => [...$ability, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                    'step_up' => true, 'label' => 'Bearbeitung von Begriffen einschränken'],
            ],
            'roles' => ['reader' => ['terms.read'], 'restrictor' => ['terms.restrict_processing', 'terms.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'governance.subject_access' => $withRestrictor ? ['restrictor'] : ['reader']],
        ];
    }

    private function person(string $subject, ?Organization $organization = null): Account
    {
        $account = Account::query()->create(['issuer' => self::ISSUER, 'subject' => $subject]);
        Membership::query()->create(['account_id' => $account->id, 'organization_id' => ($organization ?? $this->schuleA)->id,
            'status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'manual']);

        return $account;
    }

    /** Zuweisung wirksam machen, bei Bedarf mit zweiter Person. */
    private function holder(string $subject, string $role = 'governance.subject_access'): RoleAssignment
    {
        $account = $this->person($subject);
        $by = $this->person($subject.'-a');
        $assignments = app(RoleAssignments::class);
        if (str_starts_with($role, 'governance.')) {   // nur zusätzlich zu einer Rolle der Schulverwaltung
            $assignments->request($this->schuleA, $account, 'administration.clerk', ['organization' => (string) $this->schuleA->id],
                new DateTimeImmutable('-1 hour'), null, null, $by, 'SCH-2026-B1', 'test-op');
        }
        $assignment = $assignments->request($this->schuleA, $account, $role, ['organization' => (string) $this->schuleA->id],
            new DateTimeImmutable('-1 hour'), null, null, $by, 'SCH-2026-B1', 'test-op');
        if ($assignment->state === RoleAssignment::REQUESTED) {
            $assignment = $assignments->approve($assignment, $this->person($subject.'-b'), 'SCH-2026-B1', 'test-op');
        }
        $this->assertSame(RoleAssignment::ACTIVE, $assignment->state);

        return $assignment;
    }

    /** Verlauf der Entzüge gilt als vollständig (älter als 30 Tage). */
    private function historyComplete(): void
    {
        RegisterGuard::state();
        DB::table('ident_state')->where('id', 1)->update(['access_losses_since' => Carbon::now()->subDays(40)]);
    }

    /** @param  array<string, mixed>  $body */
    private function ask(array $body, ?string $token = null): TestResponse
    {
        return $this->postJson('/api/v1/access/staffing', $body, ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /** @param  array<string, mixed>  $extra */
    private function roles(array $extra = []): TestResponse
    {
        return $this->ask(['organization_id' => (string) $this->schuleA->id, 'nonce' => self::NONCE, 'roles' => ['restrictor'], ...$extra]);
    }

    public function test_answers_only_a_level_and_starts_with_withdrawn(): void
    {
        $response = $this->roles()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $body = $response->json();
        $this->assertSame(['organization_id', 'module', 'nonce', 'level', 'withdrawn_30d', 'generated_at'], array_keys($body));
        $this->assertSame([strtolower((string) $this->schuleA->id), 'glossary', self::NONCE, 'none', true],
            [$body['organization_id'], $body['module'], $body['nonce'], $body['level'], $body['withdrawn_30d']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $body['generated_at']);
        $this->assertTrue($response->json('withdrawn_30d'), 'C2: Verlauf jünger als 30 Tage');

        $this->historyComplete();
        $this->assertSame(['none', false], [$this->roles()->json('level'), $this->roles()->json('withdrawn_30d')]);

        $first = $this->holder('s-1');
        $this->assertSame('one', $this->roles()->json('level'));
        $this->holder('s-2');
        $response = $this->roles();
        $this->assertSame(['many', false], [$response->json('level'), $response->json('withdrawn_30d')]);
        $this->assertStringNotContainsString((string) $first->account_id, (string) $response->getContent());

        $this->holder('t-1', 'pedagogy.teacher');
        $this->assertSame('many', $this->roles()->json('level'), 'Lehrperson zählt nicht');
    }

    public function test_restore_of_a_backup_marks_withdrawn_again(): void
    {
        $this->historyComplete();
        DB::table('ident_state')->where('id', 1)->update(['register_applied_at' => Carbon::now()->subDays(2)]);
        $this->assertTrue($this->roles()->json('withdrawn_30d'));
    }

    public function test_revoke_suspend_and_lock_count_as_withdrawn_without_an_account(): void
    {
        $this->historyComplete();
        $assignment = $this->holder('s-3');
        app(RoleAssignments::class)->suspend($assignment, 'SCH-2026-B2', 'test-op');
        $this->assertSame(['none', true], [$this->roles()->json('level'), $this->roles()->json('withdrawn_30d')]);
        $loss = DB::table('access_losses')->sole();
        $this->assertSame(['glossary', 'restrictor', Carbon::now()->utc()->toDateString()], [$loss->module, $loss->target, (string) $loss->lost_on]);
        $this->assertSame(['organization_id', 'module', 'target', 'lost_on'], array_keys((array) $loss), 'kein Konto');

        DB::table('access_losses')->delete();
        $other = $this->holder('s-4');
        app(AccountAccess::class)->lock(Account::query()->findOrFail($other->account_id), 'locked');
        $this->assertSame(['none', true], [$this->roles()->json('level'), $this->roles()->json('withdrawn_30d')], 'Sperre im Anmeldedienst');

        DB::table('access_losses')->delete();
        $third = $this->holder('s-5');
        app(RoleAssignments::class)->revoke($third, 'SCH-2026-B3', 'test-op');
        $this->assertTrue($this->roles()->json('withdrawn_30d'));

        $this->travel(32)->days();
        DB::table('ident_state')->where('id', 1)->update(['access_losses_since' => Carbon::now()->subDays(60)]);
        $this->assertFalse($this->roles()->json('withdrawn_30d'));
        $this->assertSame(1, app(Staffing::class)->prune());
    }

    public function test_an_expired_assignment_counts_as_withdrawn(): void
    {
        $this->historyComplete();
        $account = $this->person('s-6');
        $assignments = app(RoleAssignments::class);
        $assignments->request($this->schuleA, $account, 'administration.clerk', ['organization' => (string) $this->schuleA->id],
            new DateTimeImmutable('-1 hour'), null, null, $this->person('s-6-c'), 'SCH-2026-B4', 'test-op');
        $assignment = $assignments->request($this->schuleA, $account, 'governance.subject_access', ['organization' => (string) $this->schuleA->id],
            new DateTimeImmutable('-2 days'), new DateTimeImmutable('-1 hour'), null, $this->person('s-6-a'), 'SCH-2026-B4', 'test-op');
        if ($assignment->state === RoleAssignment::REQUESTED) {
            $assignments->approve($assignment, $this->person('s-6-b'), 'SCH-2026-B4', 'test-op');
        }
        $this->assertSame(['none', true], [$this->roles()->json('level'), $this->roles()->json('withdrawn_30d')]);
    }

    public function test_a_manifest_that_drops_the_role_counts_as_withdrawn(): void
    {
        $this->historyComplete();
        $this->holder('s-7');
        $this->travel(1)->seconds();   // zuletzt freigegebene Fassung gilt (Zeitstempel auf Sekunden)
        $this->approveManifest(self::access(false));
        $this->assertSame(1, DB::table('access_losses')->where('module', 'glossary')->where('target', 'restrictor')->count(), 'C3');
        $this->assertSame(['none', true], [$this->roles()->json('level'), $this->roles()->json('withdrawn_30d')]);
    }

    public function test_hold_counts_only_the_core_template_for_the_whole_organization(): void
    {
        $this->historyComplete();
        $hold = fn () => $this->ask(['organization_id' => (string) $this->schuleA->id, 'nonce' => self::NONCE, 'rights' => ['access.audit.hold']]);
        $this->assertSame('none', $hold()->assertOk()->json('level'));
        $this->holder('h-1', 'governance.security_officer');
        $this->assertSame('one', $hold()->json('level'));
        $this->holder('s-8');
        $this->assertSame('one', $hold()->json('level'), 'subject_access gibt den Halt nicht');
        $this->assertSame(1, app(Staffing::class)->holdCount((string) $this->schuleA->id));
    }

    public function test_invalid_requests_are_rejected_and_logged_without_roles_or_nonce(): void
    {
        $org = (string) $this->schuleA->id;
        foreach ([
            ['organization_id' => $org, 'nonce' => self::NONCE],
            ['organization_id' => $org, 'nonce' => self::NONCE, 'roles' => ['restrictor'], 'rights' => ['access.audit.hold']],
            ['organization_id' => $org, 'nonce' => 'kurz', 'roles' => ['restrictor']],
            ['organization_id' => $org, 'nonce' => self::NONCE, 'roles' => ['restrictor'], 'account_id' => 'x'],
            ['organization_id' => $org, 'nonce' => self::NONCE, 'roles' => ['restrictor', 'restrictor']],
            ['organization_id' => $org, 'nonce' => self::NONCE, 'roles' => []],
            ['organization_id' => $org, 'nonce' => self::NONCE, 'rights' => ['terms.read']],
            ['organization_id' => 'keine-uuid', 'nonce' => self::NONCE, 'roles' => ['restrictor']],
        ] as $body) {
            $this->ask($body)->assertStatus(422);
        }
        $this->roles(['roles' => ['reader']])->assertStatus(422);   // C1
        $this->ask(['organization_id' => (string) $this->schuleB->id, 'nonce' => self::NONCE, 'roles' => ['restrictor']])->assertNotFound();
        $this->ask(['organization_id' => '0193a1b2-0000-7000-8000-00000000dead', 'nonce' => self::NONCE, 'roles' => ['restrictor']])->assertNotFound();
        $this->postJson('/api/v1/access/staffing', ['organization_id' => $org])->assertUnauthorized();

        $events = DB::table(SecurityLog::table())->where('action', 'ident.access_staffing')->get();
        $this->assertCount(11, $events, 'C4: auch abgewiesene');
        $all = (string) json_encode($events->all());
        $this->assertStringNotContainsString(self::NONCE, $all);
        $this->assertStringNotContainsString('restrictor', $all);
        $this->assertSame(['invalid', 'not_found', 'role_rejected'],
            $events->map(fn ($e) => json_decode((string) $e->details, true)['outcome'])->unique()->sort()->values()->all());
    }

    public function test_a_token_for_another_scope_is_refused(): void
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'glossary-t', '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => ['ident:access.state'], '--organization' => [$this->schuleA->name]])->assertSuccessful();
        $other = app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), ModuleInstance::query()->where('name', 'glossary-t')->sole(), 'test')['plain'];
        $this->roles()->assertOk();
        $this->ask(['organization_id' => (string) $this->schuleA->id, 'nonce' => self::NONCE, 'roles' => ['restrictor']], $other)->assertForbidden();
    }

    public function test_queries_per_organization_are_limited(): void
    {
        config(['ident.access_staffing.per_org_hour' => 2]);
        $this->roles()->assertOk();
        $this->roles()->assertOk();
        $this->roles()->assertStatus(429)->assertHeader('Retry-After');
    }
}
