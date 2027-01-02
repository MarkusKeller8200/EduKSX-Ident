<?php

namespace Tests\Feature;

use App\Access\AccessChanges;
use App\Access\AccessRegister;
use App\Access\AccountAccess;
use App\Access\PlatformAssignments;
use App\Claims\TokenRefused;
use App\Models\Account;
use App\Models\ClientBinding;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\OutboxEvent;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Plattformrollen (#36 T8; R45, E41, E61, E62, E64, E87, E88). Nur erfundene Daten. */
final class PlatformAssignmentsTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    private const ORDER = 'BETR-2026-4';

    /** Manifest mit Plattformkontext: Verwaltung, Kontrolle und eine fachliche Rolle neben den Rollen der Schulen. */
    private function hybrid(): void
    {
        $platform = ['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true, 'inheritable' => false, 'delegable' => false];
        $access = self::access();
        $access['mode'] = 'hybrid';
        $access['abilities'] = array_map(fn (array $a): array => [...$a, 'context' => 'organization'], $access['abilities']);
        $access['abilities'] += [
            'rights.manage' => self::ability([...$platform, 'category' => 'access', 'label' => 'Rechte verwalten']),
            'log.read' => self::ability([...$platform, 'category' => 'governance', 'label' => 'Kontrolle']),
            'proposals.moderate' => self::ability([...$platform, 'label' => 'Vorschläge moderieren']),
        ];
        $access['roles'] += ['platform_admin' => ['rights.manage'], 'platform_control' => ['log.read'], 'moderation' => ['proposals.moderate']];
        $access['functional_platform_roles'] = ['moderation'];
        $this->approveManifest($access);
    }

    /** @param  array<string, mixed>  $access */
    private function approveManifest(array $access): void
    {
        $this->travel(2)->seconds();   // zuletzt freigegeben gilt, auf die Sekunde genau
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $fingerprint = AccessManifest::fingerprint($access);
        if (! in_array('moderation', $access['functional_platform_roles'] ?? [], true)) {
            $this->assertTrue($register->approve($this->glossary, $fingerprint, 'test-op'));

            return;
        }
        // neue fachliche Plattformrolle: zweite Person (#177, FS9 b)
        $register->request($this->glossary, $fingerprint, $this->person('manifest-1-'.substr($fingerprint, 0, 8)), 'op-1');
        $register->confirm($this->glossary, $fingerprint, $this->person('manifest-2-'.substr($fingerprint, 0, 8)), 'op-2');
    }

    private function until(string $offset = '+6 months'): DateTimeImmutable
    {
        return now()->toDateTimeImmutable()->modify($offset);
    }

    private function active(Account $account, string $role, Account $by, Account $second, string $until = '+11 months'): PlatformAssignment
    {
        $service = app(PlatformAssignments::class);
        $request = $service->request($this->glossary, $account, $role, $this->until($until), $by, self::ORDER, 'op-1');
        $this->assertSame(RoleAssignment::REQUESTED, $request->state);

        return $service->approve($request, $second, self::ORDER, 'op-2');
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
    private function tokenOf(string $subject): array
    {
        return self::appended($this->claims(['user' => ['id' => $subject], 'application' => ['client_id' => 'client-glossary']])->assertOk());
    }

    public function test_second_person_with_own_account_and_own_operator_id(): void
    {
        $this->hybrid();
        [$a, $b, $c] = [$this->person('700'), $this->person('701'), $this->person('702')];
        $service = app(PlatformAssignments::class);
        $this->refused(fn () => $service->request($this->glossary, $a, 'platform_admin', $this->until(), $a, self::ORDER, 'op-1'), 'sich selbst');
        $this->refused(fn () => $service->request($this->glossary, $a, 'platform_admin', $this->until('+13 months'), $b, self::ORDER, 'op-1'), '12 Monate');
        $this->refused(fn () => $service->request($this->glossary, $a, 'reader', $this->until(), $b, self::ORDER, 'op-1'), 'keine Plattformrolle');
        $this->refused(fn () => $service->request($this->glossary, $a, 'platform_information_security', $this->until(), $b, self::ORDER, 'op-1'), 'geklärt');

        $request = $service->request($this->glossary, $a, 'platform_admin', $this->until(), $b, self::ORDER, 'op-1');
        $this->assertArrayNotHasKey('eduksx_platform', $this->tokenOf('700'), 'ein Antrag gibt nichts');
        $this->refused(fn () => $service->request($this->glossary, $a, 'platform_admin', $this->until(), $b, self::ORDER, 'op-1'), 'bereits');
        $this->refused(fn () => $service->approve($request, $b, self::ORDER, 'op-2'), 'zweite Person');
        $this->refused(fn () => $service->approve($request, $a, self::ORDER, 'op-2'), 'zweite Person');
        $this->refused(fn () => $service->approve($request, $c, self::ORDER, 'OP-1'), 'andere Betreiberperson');
        app(AccountAccess::class)->lock($c, 'locked');
        $this->refused(fn () => $service->approve($request, $c, self::ORDER, 'op-2'), 'handelnde Konto');
        app(AccountAccess::class)->unlock($c, 'locked');
        $service->approve($request, $c, self::ORDER, 'op-2');

        $claims = $this->tokenOf('700');
        $this->assertSame([['role' => 'platform_admin', 'assignment' => $request->id, 'valid_until' => $request->valid_until->utc()->format('Y-m-d\TH:i:s\Z')]], $claims['eduksx_platform']['modules']['glossary']);
        $this->assertSame([], $claims['eduksx_orgs']);
        $this->assertArrayNotHasKey('eduksx_roles', $claims, 'keine Rechte in einer Organisation (R45)');
        $token = ['iss' => self::ISSUER, 'sub' => '700', 'aud' => 'glossary', 'iat' => now()->timestamp, 'exp' => now()->timestamp + 300, ...$claims];
        $this->assertCount(1, PlatformClaim::read($token, 'glossary', 'glossary')->entries);
        $this->assertArrayNotHasKey('eduksx_platform', $this->tokenOf('701'));
    }

    public function test_a_platform_role_opens_no_application_bound_to_a_school(): void
    {
        $this->hybrid();
        $this->active($this->person('705', $this->schuleA), 'moderation', $this->person('706'), $this->person('707'));
        $this->assertArrayHasKey('eduksx_platform', $this->tokenOf('705'));
        $this->moduleInstance('inst-a', 'ident:access.state', $this->schuleA, $this->schuleB);
        ClientBinding::query()->create(['client_id' => 'client-schule-a', 'instance_id' => ModuleInstance::query()->sole()->id, 'module_id' => $this->glossary->id, 'organization_id' => $this->schuleA->id,
            'bound_organization' => $this->schuleA->id, 'state' => ClientBinding::ACTIVE]);
        $this->claims(['user' => ['id' => '705'], 'application' => ['client_id' => 'client-schule-a']])->assertOk()
            ->assertExactJson(['forwardedStatusCode' => 403, 'forwardedErrorMessage' => TokenRefused::MESSAGE]);   // OA4

        // ohne Zuordnung und an zwei Schulen: Token nur mit der Plattformrolle (E61), bei gesperrtem Konto keines
        $both = $this->person('708', $this->schuleA, $this->schuleB);
        $this->grant($both, 'pedagogy.teacher', $this->person('709', $this->schuleA));
        $this->grant($both, 'pedagogy.teacher', $this->person('711', $this->schuleB), null, $this->schuleB);
        $this->assertSame([], $this->tokenOf('708'));
        $this->active($both, 'moderation', $this->person('712'), $this->person('713'));
        $this->assertSame(['eduksx_orgs', 'eduksx_platform'], array_keys($this->tokenOf('708')));
        app(AccountAccess::class)->lock($both, 'locked');
        $this->assertSame([], $this->tokenOf('708'));
    }

    public function test_module_reads_the_state_of_the_platform(): void
    {
        $token = $this->moduleInstance('platform-a', 'ident:access.state', $this->schuleA);
        $get = fn (string $query = '') => $this->getJson('/api/v1/access/state?context=platform'.$query, ['Authorization' => "Bearer {$token}"]);
        $get()->assertNotFound();   // Modul ohne Plattformrollen
        $this->hybrid();
        $get('&organization_id='.$this->schuleA->id)->assertStatus(422);
        $this->assertSame(1, $get()->assertOk()->json('security_version'), 'neue Konfiguration der Plattform');

        [$a, $b, $c] = [$this->person('710'), $this->person('711'), $this->person('712')];
        $assignment = $this->active($a, 'moderation', $b, $c);
        $service = app(PlatformAssignments::class);
        $service->suspend($assignment, self::ORDER, 'op-1');
        $this->assertArrayNotHasKey('eduksx_platform', $this->tokenOf('710'));
        $state = $get()->assertOk()->json();
        $this->assertSame([], Schemas::errors('access-state', $state, 'v2'));
        $this->assertSame(['platform', 2, [$assignment->id]], [$state['context'], $state['security_version'], array_column($state['entries'], 'id')]);
        $this->assertSame(app(AccessRegister::class)->current($this->glossary)?->fingerprint, $state['configuration_version']);
        $event = json_decode((string) OutboxEvent::query()->where('type', 'ident.access.changed')->orderByDesc('id')->firstOrFail()->payload, true);
        $this->assertSame('platform', $event['data']['context']);
        $this->assertArrayNotHasKey('organization_id', $event['data']);

        $this->refused(fn () => $service->resume($assignment, $a, self::ORDER, 'op-2'), 'niemand selbst');
        $service->resume($assignment, $b, self::ORDER, 'op-2');
        app(AccountAccess::class)->lock($a, 'deactivated');
        app(AccountAccess::class)->unlock($a, 'deactivated');
        $since = $get('&since=2')->assertOk()->json();
        $this->assertSame([], Schemas::errors('access-state', $since, 'v2'));
        $this->assertSame([['assignment', 'unlocked'], ['account', 'locked'], ['account', 'unlocked']],
            array_map(fn (array $e): array => [$e['kind'], $e['effect']], $since['entries']));
        $this->assertDatabaseMissing('access_changes', ['ref' => '710']);

        // aufgehobene Sperren fallen aus dem Verlauf, danach vollständiger Stand (IA6)
        $this->travel(10)->minutes();
        $this->assertSame(6, app(AccessChanges::class)->prune(), 'fünf der Plattform, eine der Organisation');
        $this->assertTrue($get('&since=1')->assertOk()->json('complete'));
    }

    public function test_light_tier_needs_rights_administration_and_is_sighted_by_someone_else(): void
    {
        $this->hybrid();
        [$admin, $b, $c, $person] = [$this->person('720'), $this->person('721'), $this->person('722'), $this->person('723')];
        $service = app(PlatformAssignments::class);
        $this->refused(fn () => $service->grant($this->glossary, $person, 'moderation', $this->until(), $admin, self::ORDER, 'op-1'), 'Rechteverwaltung');
        $this->active($admin, 'platform_admin', $b, $c);
        $this->refused(fn () => $service->grant($this->glossary, $person, 'platform_control', $this->until(), $admin, self::ORDER, 'op-1'), 'zweite Person');
        $this->refused(fn () => $service->grant($this->glossary, $admin, 'moderation', $this->until(), $admin, self::ORDER, 'op-1'), 'sich selbst');
        $light = $service->grant($this->glossary, $person, 'moderation', $this->until(), $admin, self::ORDER, 'op-1');
        $this->assertSame(RoleAssignment::ACTIVE, $light->state);
        $this->assertCount(1, $this->tokenOf('723')['eduksx_platform']['modules']['glossary']);
        $this->assertSame(1, $service->run('planer')['unsighted']);
        $this->refused(fn () => $service->sight($light, $admin, self::ORDER, 'op-2'), 'jemand anderes');
        $this->refused(fn () => $service->sight($light, $b, self::ORDER, 'op-1'), 'jemand anderes');
        $service->sight($light, $b, self::ORDER, 'op-2');
        $this->assertSame(0, $service->run('planer')['unsighted']);

        // Vergabe nie zusammen mit Kontrolle (FP3)
        $this->active($admin, 'platform_control', $b, $c);
        $this->refused(fn () => $service->grant($this->glossary, $this->person('724'), 'moderation', $this->until(), $admin, self::ORDER, 'op-1'), 'Kontrollrecht');
    }

    public function test_missed_review_locks_but_never_the_last_administration(): void
    {
        $this->hybrid();
        [$a, $b, $c] = [$this->person('730'), $this->person('731'), $this->person('732')];
        $admin = $this->active($a, 'platform_admin', $b, $c);
        $moderator = $this->active($b, 'moderation', $a, $c);
        $service = app(PlatformAssignments::class);
        $this->refused(fn () => $service->revoke($admin, self::ORDER, 'op-1'), 'letzte');

        $this->travelTo(now()->addMonths(6)->addDay());
        $this->assertSame(2, $service->run('planer')['reviews']);
        $this->refused(fn () => $service->review($moderator, $b, self::ORDER, 'op-1'), 'niemand selbst');
        $this->travel(31)->days();
        $result = $service->run('planer');
        $this->assertSame([1, 1], [$result['suspended'], $result['last']]);
        $this->assertSame([RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], [$admin->refresh()->state, $moderator->refresh()->state]);
        $this->assertDatabaseHas('platform_access_changes', ['ref' => $moderator->id, 'effect' => 'locked']);
        $service->review($admin, $b, self::ORDER, 'op-1');
        $this->assertSame(0, $service->run('planer')['last']);
    }

    public function test_lock_cannot_be_bypassed_and_stale_requests_end(): void
    {
        $this->hybrid();
        [$a, $b, $c] = [$this->person('760'), $this->person('761'), $this->person('762')];
        $service = app(PlatformAssignments::class);
        $assignment = $this->active($a, 'moderation', $b, $c, '+20 days');
        $service->suspend($assignment, self::ORDER, 'op-1');
        $this->refused(fn () => $service->request($this->glossary, $a, 'moderation', $this->until(), $b, self::ORDER, 'op-1'), 'gesperrt');

        // Antrag mit abgelaufener Gültigkeit hält keinen neuen auf und verfällt
        $service->request($this->glossary, $c, 'moderation', $this->until('+5 days'), $b, self::ORDER, 'op-1');
        $this->travel(6)->days();
        $service->request($this->glossary, $c, 'moderation', $this->until(), $b, self::ORDER, 'op-1');
        $this->assertSame([1, 1], [$service->run('planer')['expired'], $service->run('planer')['requests']]);

        // Freigabe des Kontos hebt die Sperre auch auf, wenn die Rolle inzwischen entzogen ist
        app(AccountAccess::class)->lock($a, 'locked');
        $service->revoke($assignment->refresh(), self::ORDER, 'op-1');
        app(AccountAccess::class)->unlock($a, 'locked');
        $this->assertSame('unlocked', DB::table('platform_access_changes')->where('kind', 'account')->where('ref', '760')->orderByDesc('id')->value('effect'));
    }

    public function test_a_new_manifest_without_the_role_ends_it_and_raises_the_version(): void
    {
        $this->hybrid();
        $assignment = $this->active($this->person('740'), 'moderation', $this->person('741'), $this->person('742'));
        $old = $this->tokenOf('740')['eduksx_platform']['version'];
        $this->approveManifest(self::access());
        $this->assertArrayNotHasKey('eduksx_platform', $this->tokenOf('740'));
        $this->assertDatabaseHas('platform_access_changes', ['kind' => 'configuration', 'effect' => 'replaced']);
        $this->assertNotSame($old, DB::table('platform_access_changes')->orderByDesc('id')->value('ref'));

        // Löschung des Kontos: Zuweisung geht mit
        $assignment->account->delete();
        $this->assertDatabaseMissing('platform_assignments', ['id' => $assignment->id]);
    }

    public function test_commands_and_locked_accounts(): void
    {
        $this->hybrid();
        [$a, $b, $c] = [$this->person('750'), $this->person('751'), $this->person('752')];
        $args = ['--module' => 'glossary', '--account' => $a->id, '--role' => 'moderation', '--until' => $this->until()->format('Y-m-d\TH:i:s\Z'), '--by' => $b->id, '--order' => self::ORDER];
        app(AccountAccess::class)->lock($a, 'locked');
        $this->artisan('ident:platform', ['action' => 'request', ...$args, '--operator' => 'op-1'])->expectsOutputToContain('gesperrt')->assertFailed();
        app(AccountAccess::class)->unlock($a, 'locked');
        $this->artisan('ident:platform', ['action' => 'request', ...$args, '--operator' => 'op-1'])->expectsOutputToContain('zweite Person')->assertSuccessful();
        $id = PlatformAssignment::query()->sole()->id;
        $this->artisan('ident:platform', ['action' => 'approve', 'assignment' => $id, '--by' => $c->id, '--order' => self::ORDER, '--operator' => 'op-2'])->assertSuccessful();
        $this->artisan('ident:platform', ['action' => 'list', '--module' => 'glossary', '--operator' => 'op-2'])->expectsOutputToContain($id)->assertSuccessful();
        $this->artisan('ident:platform', ['action' => 'maintain', '--operator' => 'planer'])->assertSuccessful();
        $this->artisan('ident:platform', ['action' => 'revoke', 'assignment' => $id, '--order' => self::ORDER, '--operator' => 'op-1'])->assertSuccessful();
        $this->artisan('ident:platform', ['action' => 'revoke', 'assignment' => 'frei-er-text', '--order' => self::ORDER, '--operator' => 'op-1'])->assertFailed();
        $this->assertDatabaseHas('security_events', ['action' => 'ident.platform_role.approve']);
        $this->artisan('ident:platform', ['action' => 'request', ...$args, '--until' => '2027-13-01T00:00Z', '--operator' => 'op-1'])->expectsOutputToContain('gültiges Datum')->assertFailed();
        $this->artisan('ident:platform', ['action' => 'request', ...$args, '--operator' => 'Bestaetigende-Stelle'])->expectsOutputToContain('Betreiberkennung')->assertFailed();
        $this->assertNotNull(ConnectedModule::findByKey('glossary'));

        // offener Antrag verfällt nach 30 Tagen
        app(PlatformAssignments::class)->request($this->glossary, $c, 'moderation', $this->until(), $b, self::ORDER, 'op-1');
        $this->travel(31)->days();
        $this->assertSame(1, app(PlatformAssignments::class)->run('planer')['expired']);
    }

    public function test_operation_and_audit_role_never_meet(): void
    {
        $this->hybrid();
        $access = $this->glossary->manifest['access'];
        $this->approveManifest([...$access, AccessManifest::OPERATOR_ROLE => 'platform_admin']);
        $service = app(PlatformAssignments::class);
        [$a, $b, $c, $d] = [$this->person('800'), $this->person('801'), $this->person('802'), $this->person('803')];
        $request = fn (Account $account, string $role) => $service->request($this->glossary, $account, $role, $this->until(), $d, self::ORDER, 'op-1');

        // Betriebsrolle zuerst: beantragt, wirksam, gesperrt und innert 12 Monaten nach dem Ende
        $this->active($d, 'platform_admin', $b, $c);
        $held = $request($a, 'platform_admin');
        $this->refused(fn () => $request($a, PlatformAudit::ROLE), '(PP5)');
        $service->approve($held, $c, self::ORDER, 'op-2');
        $this->refused(fn () => $request($a, PlatformAudit::ROLE), '(PP5)');
        $service->suspend($held, self::ORDER, 'op-1');
        $this->refused(fn () => $request($a, PlatformAudit::ROLE), '(PP5)');
        $service->revoke($held->refresh(), self::ORDER, 'op-1');
        // das Modul benennt die Betriebsrolle um: die Karenz bleibt
        $this->approveManifest([...$access, AccessManifest::OPERATOR_ROLE => 'platform_control']);
        $this->travel(11)->months();
        $this->refused(fn () => $request($a, PlatformAudit::ROLE), '(PP5)');
        $this->travel(2)->months();
        $this->refused(fn () => $request($a, PlatformAudit::ROLE), '(RO16, PP12)');   // Karenz vorbei, die Rolle bleibt bis zur Klärung gesperrt

        // umgekehrt, auch aus einem anderen Modul; ein abgelehnter Antrag zählt nicht
        $other = ConnectedModule::query()->where('id', '!=', $this->glossary->id)->first() ?? $this->connectModule('registry');
        $row = PlatformAssignment::query()->create(['module_id' => $other->id, 'account_id' => $b->id, 'role' => PlatformAudit::ROLE, 'tier' => PlatformAssignment::STANDARD, 'state' => RoleAssignment::REJECTED,
            'valid_from' => now(), 'valid_until' => now()->addMonth(), 'requested_by' => $c->id, 'requested_operator' => 'op-1', 'decided_at' => now(), 'ended_at' => now(), 'order_reference' => self::ORDER, 'operator' => 'op-1']);
        $open = $request($b, 'platform_control');
        $row->update(['state' => RoleAssignment::ACTIVE, 'ended_at' => null]);
        $this->refused(fn () => $service->approve($open, $c, self::ORDER, 'op-2'), '(PP5)');
        $service->reject($open, self::ORDER, 'op-1');
        $this->refused(fn () => $request($b, 'platform_control'), '(PP5)');
        $this->assertSame(RoleAssignment::REQUESTED, $request($b, 'platform_admin')->state);   // keine Betriebsrolle mehr

        // die Abweisung steht im Protokoll, mit dem Grund
        $this->artisan('ident:platform', ['action' => 'request', '--module' => 'glossary', '--account' => $b->id, '--role' => 'platform_control', '--by' => $c->id,
            '--until' => now()->addMonth()->utc()->format('Y-m-d\TH:i:s\Z'), '--order' => self::ORDER, '--operator' => 'op-1'])->assertFailed();
        $this->assertStringContainsString('separation_of_duties', (string) DB::table('security_events')->where('action', 'ident.platform_role.request')->latest('id')->value('details'));
    }
}
