<?php

namespace Tests\Feature;

use App\Accounts\RegisterGuard;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\PasskeyPolicy;
use App\Models\RoleAssignment;
use App\Modules\UrlGuard;
use App\Passkeys\EnforcementStates;
use App\Passkeys\PasskeyDuty;
use App\Passkeys\PasskeyPolicies;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Passkey-Pflicht (#118, #130; KONZEPT-ANMELDUNG §3d PP1, PP7, PP10, PM1 bis PM4, PD1 bis PD9). Nur erfundene Daten. */
final class PasskeyDutyTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    private const CLAIM = 'eduksx_passkey_required';

    private function enable(?Organization $organization, int $grace = 30): PasskeyPolicy
    {
        config(['ident.passkeys.trial_passed' => true]);

        return app(PasskeyPolicies::class)->enable($organization, $grace, true, 'SCH-2026-30', 'op-1');
    }

    private function required(Account $account): bool
    {
        return app(PasskeyDuty::class)->required($account);
    }

    /** Laufende Zuweisung ohne den Weg über Antrag und Genehmigung. */
    private function role(Account $account, string $role, Organization $organization): RoleAssignment
    {
        return RoleAssignment::query()->create(['organization_id' => $organization->id, 'account_id' => $account->id, 'function_role' => $role,
            'scopes' => ['organization' => $organization->id], 'valid_from' => new DateTimeImmutable('-1 minute'), 'state' => RoleAssignment::ACTIVE,
            'decided_at' => now(), 'order_reference' => 'SCH-1', 'operator' => 'test-op']);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function token(string $subject, string $function = 'function/preuserinfo', array $extra = []): array
    {
        return self::appended($this->claims(['function' => $function, 'user' => ['id' => $subject], 'application' => ['client_id' => 'client-glossary'], ...$extra])->assertOk());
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

    public function test_claim_only_in_id_token_for_persons_and_boolean(): void
    {
        $this->loginOnly();
        $account = $this->person('900', $this->schuleA);
        $this->assertFalse($this->token('900')[self::CLAIM]);
        $this->assertArrayNotHasKey(self::CLAIM, $this->token('900', 'function/preaccesstoken'));
        $this->assertArrayNotHasKey(self::CLAIM, $this->token('900', ''));
        $this->assertArrayNotHasKey(self::CLAIM, $this->token('900', extra: ['user' => ['id' => '900', 'machine' => ['name' => 'dienst']]]));
        $this->assertSame([], $this->token('unbekannt'), 'ohne Konto kein Token (#170)');

        $this->enable($this->schuleA);
        $this->travel(31)->days();
        $this->assertTrue($this->token('900')[self::CLAIM]);
        $body = (string) json_encode($this->token('900'));
        foreach (['privileg', 'exempt', 'grace', 'pupil'] as $reason) {
            $this->assertStringNotContainsString($reason, $body, 'das Token nennt nie einen Grund (PM2)');
        }
        $this->assertTrue($this->required($account));

        // Rechenfehler: das Merkmal fehlt, nie false; die übrigen Claims kommen
        Log::spy();
        // kein kaputtes SQL: PostgreSQL bräche damit die Transaktion ab, in der jeder Test läuft
        $fail = true;
        DB::listen(function (QueryExecuted $query) use (&$fail): void {
            if ($fail && str_contains($query->sql, 'passkey_exemptions')) {
                throw new RuntimeException('Test');
            }
        });
        $claims = $this->token('900');
        $this->assertArrayNotHasKey(self::CLAIM, $claims);
        $this->assertArrayHasKey('eduksx_orgs', $claims);
        Log::shouldHaveReceived('error')->withArgs(fn (string $m, array $c): bool => $m === 'ident.passkeys.failed' && array_keys($c) === ['exception'])->once();
        $fail = false;
    }

    public function test_periods_for_existing_new_and_privileged_accounts(): void
    {
        $member = $this->person('910', $this->schuleA);
        $admin = $this->person('911', $this->schuleA);
        $this->role($admin, 'org_admin', $this->schuleA);
        $other = $this->person('912', $this->schuleB);
        $this->travel(1)->days();
        $policy = $this->enable($this->schuleA);
        $this->assertFalse($this->required($member));
        $this->travel(1)->minutes();
        $this->assertTrue($this->required($this->person('913', $this->schuleA)), 'neues Konto sofort (PP11)');
        $this->travel(8)->days();
        $this->assertTrue($this->required($admin), 'privilegiert nach 7 Tagen');
        $this->assertFalse($this->required($member));
        $this->travel(22)->days();
        $this->assertTrue($this->required($member));
        $this->assertFalse($this->required($other), 'andere Schule ohne Pflicht');

        // spätere Zugehörigkeit eines bestehenden Kontos: eigene Frist
        Membership::query()->create(['account_id' => $other->id, 'organization_id' => $this->schuleA->id, 'status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'manual']);
        $this->assertFalse($this->required($other));
        $this->travel(31)->days();
        $this->assertTrue($this->required($other));

        // Aus- und Wiedereinschalten beginnt die Frist nicht neu
        app(PasskeyPolicies::class)->disable($this->schuleA, 'SCH-2', 'op-1');
        $this->assertFalse($this->required($member));
        $again = $this->enable($this->schuleA, 90);
        $this->assertTrue($policy->enabled_at->equalTo($again->enabled_at));
        $this->assertSame(30, $again->grace_days);
        $this->assertTrue($this->required($member));
        $this->refused(fn () => $this->enable($this->schuleA), 'schon eingeschaltet');
    }

    public function test_pupils_are_not_affected_but_mixed_accounts_are(): void
    {
        $pupil = $this->person('920', $this->schuleA);
        $assignment = $this->role($pupil, 'pupil.student', $this->schuleA);
        $mixed = $this->person('921', $this->schuleA);
        $this->role($mixed, 'pupil.student', $this->schuleA);
        $this->role($mixed, 'pedagogy.teacher', $this->schuleA);
        $this->travel(1)->days();
        $this->enable($this->schuleA);
        $this->travel(40)->days();
        $this->assertFalse($this->required($pupil));
        $this->assertTrue($this->required($mixed));

        // Ende als Lernende:r: ab dann gilt die Frist (PP1)
        $assignment->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => now()])->save();
        $this->assertFalse($this->required($pupil));
        $this->travel(31)->days();
        $this->assertTrue($this->required($pupil));
    }

    public function test_suspended_expired_and_earlier_pupil_roles(): void
    {
        [$suspended, $expired, $council] = [$this->person('925', $this->schuleA), $this->person('926', $this->schuleA), $this->person('927', $this->schuleA)];
        $this->role($suspended, 'pupil.student', $this->schuleA)->forceFill(['state' => RoleAssignment::SUSPENDED])->save();
        $this->role($expired, 'pupil.student', $this->schuleA)->forceFill(['valid_until' => now()->addDays(50)])->save();
        $this->role($council, 'pupil.class_council_member', $this->schuleA)->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => now()->addDays(2)])->save();
        $school = $this->role($council, 'pupil.student', $this->schuleA);
        $this->travel(1)->days();
        $this->enable($this->schuleA);
        $this->travel(40)->days();
        $this->assertFalse($this->required($suspended));
        $this->travel(15)->days();
        $this->assertFalse($this->required($expired), 'abgelaufen: Frist ab dem Ablauf');
        $school->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => now()])->save();
        $this->assertFalse($this->required($council), 'das letzte Ende zählt, nicht das Mandat davor');
        $this->travel(31)->days();
        $this->assertTrue($this->required($expired));
        $this->assertTrue($this->required($council));
        $this->assertFalse($this->required($suspended));
    }

    public function test_a_pupil_role_beside_another_role_does_not_restart_the_deadline(): void
    {
        $teacher = $this->person('928', $this->schuleA);
        $this->role($teacher, 'teaching.teacher', $this->schuleA);
        $this->travel(1)->days();
        $this->enable($this->schuleA);
        $this->travel(31)->days();
        $this->assertTrue($this->required($teacher));
        $mistake = $this->role($teacher, 'pupil.student', $this->schuleA);
        $this->travel(1)->days();
        $mistake->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => now()])->save();
        $this->travel(1)->days();
        $this->assertTrue($this->required($teacher));
    }

    public function test_a_new_address_keeps_the_last_state_for_the_report(): void
    {
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host): array => ['203.0.113.10'], true));
        $this->steckbrief(['passkey_enforcement' => 'on']);
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA);
        $instance = ModuleInstance::query()->sole();
        app(EnforcementStates::class)->read($instance);
        $this->enable($this->schuleA);
        $this->steckbrief(['passkey_enforcement' => 'off']);
        $this->artisan('ident:instance', ['action' => 'configure', 'instance' => 'glossary-a', '--url' => 'https://b.example', '--operator' => 'op-1'])->assertSuccessful();
        $this->assertDatabaseHas('passkey_alerts', ['kind' => 'lowered', 'state' => 'off']);
        $this->assertDatabaseMissing('passkey_alerts', ['kind' => 'not_enforcing']);
        $this->assertTrue($instance->refresh()->passkey_delivers, 'erst nach zwei Lesungen aufhören');
    }

    public function test_saving_unchanged_roles_keeps_their_start(): void
    {
        $membership = Membership::query()->where('account_id', $this->person('938', $this->schuleA)->id)->sole();
        ConnectedModule::query()->where('module_key', 'glossary')->update(['manifest' => json_encode(['roles' => ['editor', 'reader']])]);
        $memberships = app(Memberships::class);
        $memberships->confirm($membership, null, moduleRoles: ['glossary' => ['editor']]);
        $id = $membership->moduleRoles()->sole()->getKey();
        $memberships->confirm($membership->refresh(), null, moduleRoles: ['glossary' => ['editor', 'reader']]);
        $this->assertSame(2, $membership->moduleRoles()->count());
        $this->assertTrue($membership->moduleRoles()->whereKey($id)->exists());
        $memberships->confirm($membership->refresh(), null, moduleRoles: ['glossary' => ['reader']]);
        $this->assertSame(['reader'], $membership->moduleRoles()->pluck('role')->all());
    }

    public function test_version_one_roles_and_late_confirmation(): void
    {
        $admin = $this->person('935', $this->schuleA);
        $reader = $this->person('936', $this->schuleA);
        Membership::query()->where('account_id', $admin->id)->sole()->moduleRoles()->create(['module' => 'glossary', 'role' => 'admin']);
        Membership::query()->where('account_id', $reader->id)->sole()->moduleRoles()->create(['module' => 'glossary', 'role' => 'reader']);
        $late = $this->person('937');
        $proposal = Membership::query()->create(['account_id' => $late->id, 'organization_id' => $this->schuleA->id, 'status' => Membership::PROPOSED, 'org_role' => 'member', 'source' => 'edulog']);
        $this->travel(1)->days();
        $this->enable($this->schuleA);
        $this->travel(8)->days();
        $this->assertTrue($this->required($admin));
        $this->assertFalse($this->required($reader));
        $this->travel(40)->days();
        $memberships = app(Memberships::class);
        $memberships->confirm($proposal, null);
        $this->assertFalse($this->required($late), 'Frist ab der Bestätigung, nicht ab dem Vorschlag');
        $this->travel(20)->days();
        $memberships->confirm($proposal->refresh(), null);
        $this->travel(11)->days();
        $this->assertTrue($this->required($late), 'erneutes Bestätigen verlängert nicht');
    }

    public function test_exemption_is_limited_and_never_for_privileged_accounts(): void
    {
        [$member, $admin, $foreign] = [$this->person('930', $this->schuleA, $this->schuleB), $this->person('931', $this->schuleA), $this->person('932', $this->schuleB)];
        $this->role($admin, 'org_admin', $this->schuleA);
        $this->role($foreign, 'org_admin', $this->schuleB);
        $policies = app(PasskeyPolicies::class);
        $this->refused(fn () => $policies->exempt($member, 30, $admin, 'op-1'), 'keine Pflicht');
        $this->travel(1)->days();
        $this->enable($this->schuleA);
        $this->travel(31)->days();
        $this->assertTrue($this->required($member));
        $this->refused(fn () => $policies->exempt($member, 91, $admin, 'op-1'), '90 Tage');
        $this->refused(fn () => $policies->exempt($admin, 30, $admin, 'op-1'), 'eigene Konto');
        $this->refused(fn () => $policies->exempt($member, 30, $foreign, 'op-1'), 'jeder Organisation');
        $policies->exempt($member, 60, $admin, 'op-1');
        $this->assertFalse($this->required($member));
        $this->assertSame(['account_id', 'until', 'organizations', 'granted_by', 'operator', 'created_at', 'updated_at'],
            array_keys((array) DB::table('passkey_exemptions')->first()), 'kein Grund, kein Freitext (PP7)');

        // zweite Schule mit Pflicht: der Admin der ersten genügt nicht mehr
        $this->enable($this->schuleB);
        $this->refused(fn () => $policies->exempt($member, 30, $admin, 'op-1'), 'jeder Organisation');
        $this->travel(31)->days();
        $this->assertTrue($this->required($member), 'die Ausnahme der ersten Schule gilt nicht für die zweite');
        $this->artisan('ident:passkey', ['action' => 'exemption', '--account' => $member->id, '--operator' => 'op-1'])->expectsOutputToContain('Ausnahme seit')->assertSuccessful();

        // ein privilegiertes Recht beendet die Ausnahme sofort, der Lauf löscht sie
        $role = $this->role($member, 'org_admin', $this->schuleA);
        $this->travel(8)->days();
        $this->assertTrue($this->required($member));
        $this->assertSame(1, $policies->expire('planer'));
        $this->assertDatabaseCount('passkey_exemptions', 0);
        $role->delete();
        $this->assertDatabaseHas('security_events', ['action' => 'ident.passkey_exemption.expired']);
    }

    /** @param  array<string, mixed>|null  $auth */
    private function steckbrief(?array $auth, int $status = 200): void
    {
        $manifest = ['manifest_version' => '1', 'module' => 'glossary', 'name' => 'EduKSX Glossary', 'version' => '1.0.0', 'operation_mode' => 'central',
            'api_versions' => ['v1'], 'standards' => ['db' => '1.2.1', 'api' => '1.1.1'], 'urls' => ['up' => '/up', 'health' => '/health'], 'roles' => ['reader'], 'events_consumed' => ['ident.access.changed'], ...($auth === null ? [] : ['auth' => $auth])];
        Http::swap(new Factory);
        Http::fake(['*' => Http::response($manifest, $status)]);
    }

    public function test_state_per_instance_steers_delivery_and_never_stops_silently(): void
    {
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host): array => ['203.0.113.10'], true));
        config(['ident.passkeys.per_client' => true]);
        $this->loginOnly();
        $this->person('940', $this->schuleA);
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'), 'Modul ohne Instanz: liefern');
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA);
        $this->enable($this->schuleA);
        $instance = ModuleInstance::query()->sole();
        $states = app(EnforcementStates::class);
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'), 'nie gelesen: liefern');

        $this->steckbrief(['passkey_enforcement' => 'on']);
        $this->assertTrue($states->read($instance));
        $this->assertSame('meldet: setzt die Pflicht durch', EnforcementStates::describe($instance));
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'));

        // eine einzelne Lesung ohne Durchsetzung stoppt nichts, wird aber sofort gemeldet
        $this->steckbrief(null);
        $states->read($instance);
        $this->assertDatabaseHas('passkey_alerts', ['kind' => 'lowered', 'state' => 'none', 'organization_id' => $this->schuleA->id]);
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'));
        $this->travel(5)->minutes();
        $states->read($instance);
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'));

        // nicht erreichbar oder ungültig: letzter Stand gilt weiter
        $this->steckbrief(null, 503);
        $this->travel(11)->minutes();
        $this->assertFalse($states->read($instance));
        $this->steckbrief(['passkey_enforcement' => 'vielleicht']);
        $this->assertFalse($states->read($instance));
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'));
        $this->assertStringStartsWith('nicht erreichbar seit', EnforcementStates::describe($instance->refresh()));

        $this->steckbrief(['passkey_enforcement' => 'off']);
        $states->read($instance);
        $this->assertArrayNotHasKey(self::CLAIM, $this->token('940'), 'zweite Lesung nach 15 Minuten');

        // Rücksicherung: bis zur nächsten Lesung liefern
        RegisterGuard::renewStateId();
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'));
        $states->read($instance);
        $this->assertArrayNotHasKey(self::CLAIM, $this->token('940'));
        $this->steckbrief(['passkey_enforcement' => 'ready']);
        $states->read($instance);
        $this->assertArrayHasKey(self::CLAIM, $this->token('940'));

        // eigener Client der Instanz gehört zum Modul und hat den eigenen Stand
        $instance->forceFill(['oidc_client_id' => 'client-a'])->save();
        $this->loginOnly('client-a');
        $this->assertArrayHasKey(self::CLAIM, $this->token('940', extra: ['application' => ['client_id' => 'client-a']]));
    }

    public function test_unreachable_instances_are_reported_once_and_acknowledged(): void
    {
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host): array => ['203.0.113.10'], true));
        $admin = $this->person('950', $this->schuleA);
        $this->role($admin, 'org_admin', $this->schuleA);
        $this->enable($this->schuleA);
        $this->travel(1)->minutes();
        $this->steckbrief(null);
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA);
        $this->assertDatabaseHas('passkey_alerts', ['kind' => 'not_enforcing']);
        $this->steckbrief(null, 503);
        $states = app(EnforcementStates::class);
        $this->assertSame(1, $states->run()['failed']);
        $this->travel(8)->days();
        $states->run();
        $this->assertSame(2, $states->run()['open']);
        $id = (string) DB::table('passkey_alerts')->where('kind', 'unreachable')->value('id');
        $policies = app(PasskeyPolicies::class);
        $this->refused(fn () => $policies->acknowledge($id, $this->person('951', $this->schuleA), 'SCH-3', 'op-1'), 'Organisations-Admin');
        $policies->acknowledge($id, $admin, 'SCH-3', 'op-1');
        $this->assertSame(1, $states->run()['open'], 'derselbe Ausfall wird nicht erneut gemeldet');
        $this->travel(83)->days();
        $states->run();
        $this->assertDatabaseHas('passkey_alerts', ['kind' => 'unreachable_long']);
        $this->artisan('ident:passkey', ['action' => 'report', '--operator' => 'planer'])->expectsOutputToContain('2')->assertSuccessful();
        $this->artisan('ident:passkey', ['action' => 'read', '--operator' => 'planer'])->assertSuccessful();
        $this->artisan('ident:passkey', ['action' => 'expire', '--operator' => 'planer'])->assertSuccessful();
    }

    public function test_command_demands_trial_and_confirmations(): void
    {
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host): array => ['203.0.113.10'], true));
        $this->steckbrief(null);
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA);
        $this->person('960', $this->schuleA);
        $args = ['action' => 'enable', '--org' => $this->schuleA->id, '--order' => 'SCH-4', '--operator' => 'op-1'];
        $run = fn (array $more) => $this->artisan('ident:passkey', [...$args, ...$more]);
        $run([])->expectsOutputToContain('--ready')->assertFailed();
        $run(['--ready' => true])->expectsOutputToContain('--informed')->assertFailed();
        $all = ['--ready' => true, '--informed' => true];
        $run($all)->expectsOutputToContain('Erprobung')->assertFailed();
        config(['ident.passkeys.trial_passed' => true]);
        $run($all)->expectsOutputToContain('--accept-modules')->assertFailed();
        $run([...$all, '--accept-modules' => true])->expectsOutputToContain('kennt die Pflicht nicht')->assertSuccessful();
        $this->assertDatabaseHas('security_events', ['action' => 'ident.passkey_duty.enabled']);
        $this->artisan('ident:passkey', ['action' => 'status', '--org' => $this->schuleA->id, '--operator' => 'op-1'])->expectsOutputToContain('Pflicht: ein')->assertSuccessful();
        $this->artisan('ident:passkey', ['action' => 'status', '--operator' => 'op-1'])->assertFailed();
        $this->artisan('ident:passkey', ['action' => 'exempt', '--account' => 'x', '--operator' => 'op-1'])->expectsOutputToContain('--mfa-enforced')->assertFailed();
        $this->artisan('ident:passkey', ['action' => 'disable', '--org' => $this->schuleA->id, '--order' => 'SCH-5', '--operator' => 'op-1'])->assertSuccessful();
        $this->artisan('ident:passkey', ['action' => 'status', '--platform' => true, '--operator' => 'op-1'])->expectsOutputToContain('Pflicht: aus')->assertSuccessful();
        $this->artisan('ident:instance', ['action' => 'configure', 'instance' => 'glossary-a', '--client' => 'client-a', '--url' => 'https://a.example/', '--operator' => 'op-1'])->assertSuccessful();
        $this->artisan('ident:instance', ['action' => 'configure', 'instance' => 'glossary-a', '--client' => '', '--operator' => 'op-1'])->assertSuccessful();
        $instance = ModuleInstance::query()->sole();
        $this->assertSame([null, 'https://a.example'], [$instance->oidc_client_id, $instance->base_url]);
    }
}
