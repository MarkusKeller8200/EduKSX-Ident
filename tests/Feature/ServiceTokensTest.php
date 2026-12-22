<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\ServiceGrants;
use App\Models\Account;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\ServiceGrant;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Zugriffstoken für Dienste (#132; Plattform S2, E36, E60, E64, E65, E77 j). Nur erfundene Daten. */
final class ServiceTokensTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    private const SERVICE = '4711';

    private const ORDER = 'BETR-2026-9';

    private Account $first;

    private Account $second;

    /** Manifest mit Rechten für Dienste; Modul mit einer Instanz für Schule A. */
    private function prepare(): void
    {
        $platform = ['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true, 'inheritable' => false, 'delegable' => false];
        $access = self::access();
        $access['mode'] = 'hybrid';
        $access['abilities'] = array_map(fn (array $a): array => [...$a, 'context' => 'organization', 'scope_action' => 'read'], $access['abilities']);
        $org = ['context' => 'organization', 'actors' => ['person', 'service']];
        $access['abilities'] += [
            'entries.read' => self::ability([...$org, 'scope_action' => 'read', 'label' => 'Einträge lesen']),
            'entries.export' => self::ability([...$org, 'scope_action' => 'write', 'label' => 'Einträge ausgeben']),
            'entries.update' => self::ability(['context' => 'organization', 'scope_action' => 'write', 'label' => 'Einträge ändern']),
            'files.read' => self::ability([...$org, 'protection' => 'privileged', 'category' => 'technical', 'scope_action' => 'read', 'label' => 'Dateien lesen']),
            'lists.read' => self::ability([...$org, 'step_up' => true, 'protection' => 'privileged', 'scope_action' => 'read', 'label' => 'Listen lesen']),
            'proposals.write' => self::ability([...$platform, 'actors' => ['person', 'service'], 'scope_action' => 'write', 'label' => 'Vorschläge erfassen']),
        ];
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'scopes_offered' => ['glossary:entries.read', 'glossary:entries.write',
            'glossary:terms.read', 'glossary:files.read', 'glossary:lists.read', 'glossary:proposals.write', 'glossary:unknown.read', 'registry:entries.read']]])->save();
        $this->approveManifest($access);
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA);
        $this->first = $this->person('901', $this->schuleA);
        $this->second = $this->person('902', $this->schuleA);
    }

    /** @param  array<string, mixed>  $access */
    private function approveManifest(array $access): void
    {
        $this->travel(2)->seconds();   // zuletzt freigegeben gilt, auf die Sekunde genau
        $this->glossary->forceFill(['manifest' => [...(array) $this->glossary->manifest, 'access' => $access]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, AccessManifest::fingerprint($access), 'test-op'));
    }

    /** @param  array<string, mixed>  $change */
    private function changeAbility(string $name, array $change): void
    {
        $access = $this->glossary->refresh()->manifest['access'] ?? [];
        $access['abilities'][$name] = [...($access['abilities'][$name] ?? []), ...$change];
        $this->approveManifest($access);
    }

    /** @param  list<string>  $scopes */
    private function apply(array $scopes = ['glossary:entries.read'], ?Organization $organization = null, bool $platform = false, string $until = '+80 days', string $subject = self::SERVICE): ServiceGrant
    {
        return app(ServiceGrants::class)->request($this->glossary, $platform ? null : ($organization ?? $this->schuleA), 'registry-glossary', $subject, $scopes,
            now()->toDateTimeImmutable()->modify($until), $this->first, self::ORDER, 'op-1');
    }

    /** @param  list<string>  $scopes */
    private function active(array $scopes = ['glossary:entries.read'], bool $platform = false): ServiceGrant
    {
        return app(ServiceGrants::class)->approve($this->apply($scopes, null, $platform), $this->second, 'ADV-2026-1', self::ORDER, 'op-2');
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

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function tokenOf(string $subject = self::SERVICE, array $extra = []): array
    {
        return self::appended($this->claims([...['function' => 'function/preaccesstoken', 'user' => ['id' => $subject, 'machine' => ['name' => 'Dienst']],
            'application' => ['client_id' => 'registry-dienst']], ...$extra])->assertOk());
    }

    /** @return array<string, mixed> */
    private static function frame(): array
    {
        return ['iss' => 'https://ident.invalid', 'sub' => self::SERVICE, 'aud' => 'glossary', 'iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + 300];
    }

    public function test_service_receives_only_assigned_scopes_and_the_actor(): void
    {
        $this->prepare();
        $this->active(['glossary:entries.read']);

        // angefordert ist mehr, geliefert nur Zugewiesenes
        $claims = $this->tokenOf(extra: ['scopes' => ['glossary:files.read', 'urn:eduksx:org:'.$this->schuleB->id]]);
        $this->assertSame('glossary:entries.read', $claims['scope']);
        $this->assertSame('service', $claims['eduksx_roles']['actor']);
        $this->assertSame($this->schuleA->id, $claims['eduksx_roles']['organization_id']);
        $this->assertArrayNotHasKey('eduksx_platform', $claims);
        $this->assertArrayNotHasKey('eduksx_passkey_required', $claims);

        $read = RoleClaim::read([...self::frame(), ...$claims, 'eduksx_roles' => [...$claims['eduksx_roles'], 'modules' => (object) []]], 'glossary', $this->schuleA->id, 'glossary');
        $this->assertSame([RoleClaim::SERVICE, []], [$read->actor, $read->entries]);
        $this->assertSame(now()->toDateString(), substr((string) ServiceGrant::query()->sole()->last_issued_on, 0, 10));
    }

    public function test_modules_is_an_empty_object(): void
    {
        $this->prepare();
        $this->active();
        $response = $this->claims(['function' => 'function/preaccesstoken', 'user' => ['id' => self::SERVICE, 'machine' => ['name' => 'Dienst']]]);
        $this->assertStringContainsString('"modules":{}', (string) $response->getContent());
    }

    public function test_platform_context(): void
    {
        $this->prepare();
        $this->active(['glossary:proposals.write'], true);
        $claims = $this->tokenOf();
        $this->assertSame(['scope', 'eduksx_platform'], array_keys($claims));
        $this->assertSame('service', $claims['eduksx_platform']['actor']);
        $read = PlatformClaim::read([...self::frame(), 'eduksx_platform' => [...$claims['eduksx_platform'], 'modules' => (object) []]], 'glossary', 'glossary');
        $this->assertSame(RoleClaim::SERVICE, $read->actor);

        // das Token nennt keine Instanz: mit einer zweiten gälte es bei beiden
        $this->moduleInstance('glossary-b', 'ident:access.state', $this->schuleB);
        $this->assertSame([], $this->tokenOf());
    }

    public function test_persons_and_services_never_mix(): void
    {
        $this->prepare();
        $this->active();

        // Person mit derselben Kennung, ID-Token, unbekannte Action, Stellvertretung, unbekannter Dienst: nichts für Dienste
        $person = self::appended($this->claims(['function' => 'function/preaccesstoken', 'user' => ['id' => self::SERVICE, 'human' => ['first_name' => 'Erika']],
            'application' => ['client_id' => 'client-glossary']])->assertOk());
        $this->assertArrayNotHasKey('scope', $person);
        $this->assertArrayNotHasKey('eduksx_roles', $person);
        $this->assertSame([], $this->tokenOf(extra: ['function' => 'function/preuserinfo']));
        $this->assertSame([], $this->tokenOf(extra: ['function' => null]));
        $this->assertSame([], $this->tokenOf(extra: ['actor' => ['user_id' => '901']]));
        $this->assertSame([], $this->tokenOf('4712'));

        // Person mit Rolle: Art person, nie scope
        $member = self::appended($this->claims(['function' => 'function/preaccesstoken', 'user' => ['id' => '901'], 'application' => ['client_id' => 'client-glossary']])->assertOk());
        $this->assertSame('person', $member['eduksx_roles']['actor']);
        $this->assertArrayNotHasKey('scope', $member);

        // Dienstkonto mit der Kennung einer Person oder mit Edulog-Kennung: weder Claims noch Verknüpfung
        $this->assertSame([], $this->tokenOf('901'));
        $edulog = Account::query()->create(['issuer' => self::ISSUER, 'subject' => null, 'edulog_tech_id' => 'tech-1']);
        $this->assertSame([], $this->tokenOf('4713', ['user_metadata' => [['key' => 'edulog_techid', 'value' => base64_encode('"tech-1"')]]]));
        $this->assertNull($edulog->refresh()->subject);
        $this->refused(fn () => $this->apply(subject: '901'), 'Konto einer Person');

        // gehört die Kennung später zu einem Konto, endet der Dienst
        $this->person(self::SERVICE);
        $this->assertSame([], $this->tokenOf());
    }

    public function test_only_scopes_open_to_services(): void
    {
        $this->prepare();
        foreach (['glossary:terms.read' => 'nur Personen', 'glossary:entries.write' => 'eines der Rechte nur für Personen', 'glossary:lists.read' => 'frischer zweiter Faktor',
            'glossary:unknown.read' => 'kein Recht im Manifest', 'registry:entries.read' => 'fremdes Präfix', 'glossary:entries.delete' => 'nicht angeboten',
            'glossary:proposals.write' => 'Recht der Plattform'] as $scope => $why) {
            $this->refused(fn () => $this->apply([$scope]), $scope);
        }
        $this->refused(fn () => $this->apply(['glossary:entries.read'], null, true), 'glossary:entries.read');
        $this->refused(fn () => $this->apply([]), 'Mindestens ein Scope');
        $this->refused(fn () => $this->apply(organization: $this->schuleB), 'keiner Instanz');
        $this->assertSame(0, ServiceGrant::query()->count());
    }

    public function test_second_person_and_release_by_the_module_owner(): void
    {
        $this->prepare();
        $grants = app(ServiceGrants::class);
        $request = $this->apply();
        $this->assertSame([], $this->tokenOf());
        $this->refused(fn () => $grants->approve($request, $this->first, 'ADV-1', self::ORDER, 'op-2'), 'zweite Person');
        $this->refused(fn () => $grants->approve($request, $this->second, 'ADV-1', self::ORDER, 'OP-1'), 'zweite Person');
        $this->refused(fn () => $grants->approve($request, $this->second, null, self::ORDER, 'op-2'), '--release');
        $this->refused(fn () => $this->apply(), 'schon ein Antrag');
        $grants->approve($request, $this->second, 'ADV-1', self::ORDER, 'op-2');
        $this->assertNotSame([], $this->tokenOf());
    }

    public function test_limits_of_validity(): void
    {
        $this->prepare();
        $this->refused(fn () => $this->apply(until: '+13 months'), '12 Monate');
        $this->refused(fn () => $this->apply(until: '-1 day'), '12 Monate');
        $this->refused(fn () => $this->apply(['glossary:files.read'], until: '+91 days'), '90 Tage');
        $this->refused(fn () => $this->apply(['glossary:proposals.write'], null, true, '+91 days'), '90 Tage');
        app(ServiceGrants::class)->approve($this->apply(['glossary:files.read'], until: '+90 days'), $this->second, null, self::ORDER, 'op-2');   // Technik: ohne ADV
        $this->assertNotSame([], $this->tokenOf());
        $this->travel(91)->days();
        $this->assertSame([], $this->tokenOf());
    }

    public function test_suspend_resume_and_revoke(): void
    {
        $this->prepare();
        $grants = app(ServiceGrants::class);
        $grant = $grants->suspend($this->active(), self::ORDER, 'op-1');
        $this->assertSame([], $this->tokenOf());
        $this->assertSame([], $this->tokenOf());
        $this->assertSame(1, DB::table('security_events')->where('action', 'ident.service_token.denied')->count());   // gedrosselt
        $this->refused(fn () => $this->apply(), 'gesperrt');
        $this->refused(fn () => $grants->resume($grant, $this->second, self::ORDER, 'op-1'), 'andere Betreiberperson');
        $grants->resume($grant, $this->second, self::ORDER, 'op-2');
        $this->assertNotSame([], $this->tokenOf());
        $grants->revoke($grant, self::ORDER, 'op-1');
        $this->assertSame([], $this->tokenOf());
        $this->assertSame(2, DB::table('security_events')->where('action', 'ident.service_token.denied')->count());   // auch nach dem Entzug
    }

    public function test_a_changed_manifest_never_widens_a_confirmed_grant(): void
    {
        $this->prepare();
        $grants = app(ServiceGrants::class);
        $grant = $grants->approve($this->apply(['glossary:files.read']), $this->second, null, self::ORDER, 'op-2');
        $this->assertNotSame([], $this->tokenOf());
        $this->changeAbility('files.read', ['category' => 'functional']);   // ohne Freigabe der ADV bestätigt
        $this->assertSame([], $this->tokenOf());
        $grants->suspend($grant, self::ORDER, 'op-1');
        $this->refused(fn () => $grants->resume($grant, $this->second, self::ORDER, 'op-2'), '--release');
        $grants->revoke($grant, self::ORDER, 'op-1');

        $grants->approve($this->apply(until: '+6 months'), $this->second, 'ADV-1', self::ORDER, 'op-2');
        $this->assertNotSame([], $this->tokenOf());
        $this->changeAbility('entries.read', ['protection' => 'privileged']);   // länger als 90 Tage
        $this->assertSame([], $this->tokenOf());
        $this->changeAbility('entries.read', ['protection' => 'normal']);
        $this->assertNotSame([], $this->tokenOf());

        // Recht der Plattform hinter demselben Scope: Der Core unterscheidet die Kontexte bei Diensten nicht
        $this->changeAbility('entries.dump', self::ability(['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true,
            'inheritable' => false, 'delegable' => false, 'actors' => ['person', 'service'], 'scope_action' => 'read', 'label' => 'Alles ausgeben']));
        $this->assertSame([], $this->tokenOf());
    }

    public function test_one_service_account_keeps_its_target(): void
    {
        $this->prepare();
        $this->artisan('ident:instance', ['action' => 'assign', 'instance' => 'glossary-a', 'organization' => $this->schuleB->id, '--operator' => 'op-1'])->assertSuccessful();
        $this->active();
        $this->refused(fn () => $this->apply(organization: $this->schuleB), 'anderes Ziel');
        $this->refused(fn () => $this->apply(['glossary:proposals.write'], null, true), 'anderes Ziel');
    }

    public function test_successor_replaces_the_previous_grant(): void
    {
        $this->prepare();
        $old = $this->active();
        $next = $this->apply(['glossary:entries.read', 'glossary:files.read']);
        $this->assertSame('glossary:entries.read', $this->tokenOf()['scope']);
        app(ServiceGrants::class)->approve($next, $this->second, 'ADV-2', self::ORDER, 'op-2');
        $this->assertSame('glossary:entries.read glossary:files.read', $this->tokenOf()['scope']);
        $this->assertSame(RoleAssignment::REVOKED, $old->refresh()->state);
        $this->assertSame(1, DB::table('security_events')->where('action', 'ident.service_grant.replaced')->count());
        $this->refused(fn () => app(ServiceGrants::class)->suspend($old, self::ORDER, 'op-1'), 'Im Zustand');
    }

    public function test_changes_of_the_module_take_effect_with_the_next_token(): void
    {
        $this->prepare();
        $this->active(['glossary:entries.read', 'glossary:files.read']);
        $manifest = $this->glossary->refresh()->manifest;
        $this->glossary->forceFill(['manifest' => [...(array) $manifest, 'scopes_offered' => ['glossary:entries.read']]])->save();
        $this->assertSame('glossary:entries.read', $this->tokenOf()['scope']);
        $this->artisan('ident:instance', ['action' => 'unassign', 'instance' => 'glossary-a', 'organization' => $this->schuleA->id, '--operator' => 'op-1'])->assertSuccessful();
        $this->assertSame([], $this->tokenOf());
        $this->artisan('ident:instance', ['action' => 'assign', 'instance' => 'glossary-a', 'organization' => $this->schuleA->id, '--operator' => 'op-1'])->assertSuccessful();
        $this->assertNotSame([], $this->tokenOf());
        $this->glossary->forceFill(['active' => false])->save();
        $this->assertSame([], $this->tokenOf());
    }

    public function test_command_and_daily_run(): void
    {
        $this->prepare();
        $request = ['action' => 'request', 'grant' => 'registry-glossary', '--subject' => self::SERVICE, '--module' => 'glossary', '--scope' => ['glossary:entries.read'],
            '--until' => now()->addDays(20)->format('Y-m-d\TH:i:s\Z'), '--by' => $this->first->id, '--order' => self::ORDER, '--operator' => 'op-1'];
        $this->artisan('ident:service', $request)->expectsOutputToContain('--org=<ID> oder --platform')->assertFailed();
        $this->artisan('ident:service', [...$request, '--org' => $this->schuleA->id, '--until' => 'morgen'])->assertFailed();
        $this->artisan('ident:service', [...$request, '--org' => $this->schuleA->id])->assertSuccessful();
        $id = ServiceGrant::query()->sole()->id;
        $this->artisan('ident:service', ['action' => 'approve', 'grant' => $id, '--by' => $this->second->id, '--order' => self::ORDER, '--release' => 'ADV-1', '--operator' => 'op-2'])->assertSuccessful();
        $this->artisan('ident:service', ['action' => 'list', '--operator' => 'op-1'])->expectsOutputToContain('registry-glossary')->assertSuccessful();
        $this->assertSame(1, DB::table('security_events')->where('action', 'ident.service_grant.approve')->count());

        $this->apply(subject: '4799');
        $this->artisan('ident:service', ['action' => 'maintain', '--operator' => 'planer'])->expectsOutputToContain('1 Anträge offen, 1 enden')->assertSuccessful();
        $this->travel(31)->days();
        $this->artisan('ident:service', ['action' => 'maintain', '--operator' => 'planer'])->expectsOutputToContain('1 Anträge verfallen')->assertSuccessful();
        $this->travel(6)->years();
        $this->artisan('ident:service', ['action' => 'maintain', '--operator' => 'planer'])->expectsOutputToContain('2 gelöscht')->assertSuccessful();
    }

    public function test_deleted_requester_blocks_the_approval(): void
    {
        $this->prepare();
        $request = $this->apply();
        $this->first->delete();
        $this->refused(fn () => app(ServiceGrants::class)->approve($request, $this->second, 'ADV-1', self::ORDER, 'op-2'), 'neu gestellt');
    }
}
