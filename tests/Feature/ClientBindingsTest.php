<?php

namespace Tests\Feature;

use App\Access\AccountAccess;
use App\Claims\TokenRefused;
use App\Instances\ClientBindings;
use App\Models\Account;
use App\Models\ClientBinding;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\RoleAssignment;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Feste Organisation je Anwendung (#162, KONZEPT-ANMELDUNG §4b OA2, OA4, OA8). Nur erfundene Daten. */
final class ClientBindingsTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const ORDER = 'SCH-2026-162';

    private const CLIENT = 'client-schule-a';

    private Account $first;

    private Account $second;

    protected function setUp(): void
    {
        $this->rolesSetUp();
        $this->first = $this->person('901', $this->schuleA);
        $this->second = $this->person('902', $this->schuleA);
        $this->installation('inst-a', self::CLIENT, $this->schuleA);
        $this->installation('inst-b', 'client-schule-b', $this->schuleB);
    }

    private function installation(string $name, string $client, Organization $organization): ModuleInstance
    {
        $this->moduleInstance($name, 'ident:accounts.status', $organization);
        $instance = ModuleInstance::query()->where('name', $name)->sole();
        $instance->forceFill(['oidc_client_id' => $client])->save();

        return $instance;
    }

    private function bind(string $instance): ClientBinding
    {
        $bindings = app(ClientBindings::class);
        $b = $bindings->request(ModuleInstance::query()->where('name', $instance)->sole(), $this->first, self::ORDER, 'op-eins');

        return $bindings->approve($b, $this->second, self::ORDER, 'op-zwei');
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, mixed>
     */
    private function token(string $subject, string $client = self::CLIENT, array $scopes = ['openid']): array
    {
        $response = $this->claims(['function' => 'function/preaccesstoken', 'user' => ['id' => $subject], 'application' => ['client_id' => $client], 'scopes' => $scopes])->assertOk();
        if ($response->json('forwardedStatusCode') !== null) {
            $response->assertExactJson(['forwardedStatusCode' => 403, 'forwardedErrorMessage' => TokenRefused::MESSAGE]);

            return ['refused' => true];
        }

        return self::appended($response);
    }

    private function refused(callable $step, string $part): void
    {
        try {
            $step();
        } catch (ProblemException $e) {
            $this->assertStringContainsString($part, $e->getMessage());

            return;
        }
        $this->fail("Nicht abgewiesen: {$part}");
    }

    public function test_each_installation_gives_only_the_roles_of_its_school(): void
    {
        $both = $this->person('910', $this->schuleA, $this->schuleB);
        $this->grant($both, 'pedagogy.teacher', $this->first);
        $this->grant($both, 'org_admin', $this->person('903', $this->schuleB), null, $this->schuleB);
        $onlyB = $this->person('911', $this->schuleA, $this->schuleB);
        $this->grant($onlyB, 'pedagogy.teacher', $this->person('904', $this->schuleB), null, $this->schuleB);
        $this->bind('inst-a');
        $this->bind('inst-b');

        foreach ([[self::CLIENT, $this->schuleA], ['client-schule-b', $this->schuleB]] as [$client, $school]) {
            $c = $this->token('910', $client);
            $this->assertSame($school->id, $c['eduksx_roles']['organization_id']);
            $this->assertSame([['id' => $school->id, 'name' => $school->name]], $c['eduksx_orgs'], 'keine andere Schule der Person');
            $this->assertSame(['reader'], array_column($c['eduksx_roles']['modules']['glossary'], 'role'));
        }
        $this->assertSame(['refused' => true], $this->token('911'), 'Zuweisung nur an Schule B');
        $this->assertSame($this->schuleB->id, $this->token('911', 'client-schule-b')['eduksx_roles']['organization_id']);
        $this->assertSame(['refused' => true], $this->token('910', self::CLIENT, ['urn:eduksx:org:'.$this->schuleB->id]), 'Wunsch ist nie eine Berechtigung');
        $this->assertArrayHasKey('eduksx_roles', $this->token('910', self::CLIENT, ['urn:eduksx:org:'.$this->schuleA->id]));
        $this->assertSame(['refused' => true], $this->token('999'), 'unbekanntes Konto');
    }

    public function test_every_renewal_checks_assignment_lock_and_module(): void
    {
        $teacher = $this->person('910', $this->schuleA);
        $role = $this->grant($teacher, 'pedagogy.teacher', $this->first);
        $this->bind('inst-a');
        $this->assertArrayHasKey('eduksx_roles', $this->token('910'));

        app(AccountAccess::class)->lock($teacher, 'locked');
        $this->assertSame(['refused' => true], $this->token('910'));
        app(AccountAccess::class)->unlock($teacher, 'locked');
        $this->assertArrayHasKey('eduksx_roles', $this->token('910'));

        $this->glossary->forceFill(['active' => false])->save();
        $this->assertSame(['refused' => true], $this->token('910'));
        $this->glossary->forceFill(['active' => true])->save();

        $role->forceFill(['state' => RoleAssignment::REVOKED])->save();
        $this->assertSame(['refused' => true], $this->token('910'));
    }

    public function test_only_a_second_person_can_approve(): void
    {
        $bindings = app(ClientBindings::class);
        $instance = ModuleInstance::query()->where('name', 'inst-a')->sole();
        $b = $bindings->request($instance, $this->first, self::ORDER, 'op-eins');
        $this->assertNull(ClientBindings::forClient(self::CLIENT), 'ein Antrag wirkt nicht');
        $this->refused(fn () => $bindings->request($instance, $this->second, self::ORDER, 'op-zwei'), 'schon ein Antrag');
        $this->refused(fn () => $bindings->approve($b, $this->first, self::ORDER, 'op-zwei'), 'zweite Person');
        $this->refused(fn () => $bindings->approve($b, $this->second, self::ORDER, 'OP-EINS'), 'zweite Person');
        $this->assertSame(ClientBinding::ACTIVE, $bindings->approve($b, $this->second, self::ORDER, 'op-zwei')->state);
        $this->refused(fn () => $bindings->request($instance, $this->first, self::ORDER, 'op-eins'), 'schon zugeordnet');
    }

    public function test_a_bound_application_cannot_be_moved_around_the_second_person(): void
    {
        $b = $this->bind('inst-a');
        $op = ['--operator' => 'op-eins'];
        $this->artisan('ident:instance', ['action' => 'assign', 'instance' => 'inst-a', 'organization' => 'Schule Rollen B', ...$op])->assertFailed();
        $this->artisan('ident:instance', ['action' => 'unassign', 'instance' => 'inst-a', 'organization' => 'Schule Rollen A', ...$op])->assertFailed();
        $this->artisan('ident:instance', ['action' => 'configure', 'instance' => 'inst-a', '--client' => 'anderer', ...$op])->assertFailed();
        $this->artisan('ident:instance', ['action' => 'remove', 'instance' => 'inst-a', ...$op])->expectsConfirmation('Instanz «inst-a» entfernen und alle Tokens widerrufen?', 'yes')->assertFailed();
        $this->artisan('ident:module', ['action' => 'set-client', 'module' => 'glossary', '--client-id' => self::CLIENT, ...$op])->assertFailed();
        $this->assertSame([$this->schuleA->id], ModuleInstance::query()->where('name', 'inst-a')->sole()->organizationIds());

        // beendet: gesperrt, auch wenn die Instanz danach weg ist oder einer anderen Schule gehört
        $teacher = $this->person('910', $this->schuleA, $this->schuleB);
        $this->grant($teacher, 'pedagogy.teacher', $this->first);
        app(ClientBindings::class)->end($b, self::ORDER, 'op-eins');
        $this->assertSame(['refused' => true], $this->token('910'));
        $this->artisan('ident:module', ['action' => 'set-client', 'module' => 'glossary', '--client-id' => self::CLIENT, ...$op])->assertFailed();
        $this->artisan('ident:instance', ['action' => 'assign', 'instance' => 'inst-a', 'organization' => 'Schule Rollen B', ...$op])->assertSuccessful();
        $this->artisan('ident:instance', ['action' => 'unassign', 'instance' => 'inst-a', 'organization' => 'Schule Rollen A', ...$op])->assertSuccessful();
        $this->refused(fn () => $this->bind('inst-a'), 'anderen Organisation');
        $this->artisan('ident:instance', ['action' => 'remove', 'instance' => 'inst-a', ...$op])->expectsConfirmation('Instanz «inst-a» entfernen und alle Tokens widerrufen?', 'yes')->assertSuccessful();
        $this->assertSame(['refused' => true], $this->token('910'), 'nie zurück auf Version 1');

        // ein abgelehnter neuer Antrag gibt die Anwendung nicht frei
        $again = $this->installation('inst-a1', self::CLIENT, $this->schuleA);
        $bindings = app(ClientBindings::class);
        $bindings->reject($bindings->request($again, $this->first, self::ORDER, 'op-eins'), self::ORDER, 'op-zwei');
        $this->assertSame(['refused' => true], $this->token('910'));
        $again->forceFill(['oidc_client_id' => null])->save();

        // dieselbe Schule darf ihre Anwendung mit zweiter Person wieder in Betrieb nehmen
        $this->installation('inst-a2', self::CLIENT, $this->schuleA);
        $this->bind('inst-a2');
        $this->assertArrayHasKey('eduksx_roles', $this->token('910'));
    }

    public function test_a_deleted_organization_leaves_the_application_locked(): void
    {
        $this->bind('inst-b');
        DB::table('organizations')->where('id', $this->schuleB->id)->delete();
        $this->assertNull(ClientBinding::query()->sole()->organization_id);
        $this->person('910', $this->schuleA);
        $this->assertSame(['refused' => true], $this->token('910', 'client-schule-b'));

        // auch das ID-Token und ein entferntes Modul
        $this->bind('inst-a');
        $this->claims(['function' => 'function/preuserinfo', 'user' => ['id' => '910'], 'application' => ['client_id' => self::CLIENT]])->assertOk()->assertJsonPath('forwardedStatusCode', 403);
        DB::table('client_bindings')->where('client_id', self::CLIENT)->update(['module_id' => null]);
        $this->assertSame(['refused' => true], $this->token('910'));
    }

    public function test_the_binding_needs_an_own_application_and_exactly_one_organization(): void
    {
        $instance = ModuleInstance::query()->where('name', 'inst-a')->sole();
        $request = fn () => app(ClientBindings::class)->request($instance, $this->first, self::ORDER, 'op-eins');
        $instance->organizations()->attach($this->schuleB->id);
        $this->refused($request, 'genau einer Organisation');
        $instance->organizations()->detach($this->schuleB->id);
        $instance->forceFill(['oidc_client_id' => 'client-glossary'])->save();
        $this->refused($request, 'eigene Anwendung');
        $instance->forceFill(['oidc_client_id' => null])->save();
        $this->refused($request, 'eigene Anwendung');
    }

    public function test_without_a_binding_only_one_school_with_an_assignment_counts(): void
    {
        $person = $this->person('910', $this->schuleA, $this->schuleB);
        $this->grant($person, 'pedagogy.teacher', $this->first);
        $this->assertSame($this->schuleA->id, $this->token('910', 'client-glossary')['eduksx_roles']['organization_id'], 'Zugehörigkeit ohne Zuweisung zählt nicht');
        $this->grant($person, 'pedagogy.teacher', $this->person('903', $this->schuleB), null, $this->schuleB);
        $this->assertSame(['refused' => true], $this->token('910', 'client-glossary'), 'nie raten');
        $this->person('911', $this->schuleA, $this->schuleB);
        $this->assertArrayNotHasKey('eduksx_roles', $this->token('911', 'client-glossary'), 'ohne Zuweisung vorerst wie bisher');
    }

    public function test_refusals_are_logged_without_names_and_once_per_hour(): void
    {
        $this->bind('inst-a');
        $person = $this->person('911', $this->schuleB);
        $this->token('911');
        $this->token('911');
        $row = DB::table('security_events')->where('action', 'ident.token.refused')->sole();
        $this->assertNull($row->organization_id);
        $details = (string) json_encode($row);
        $this->assertStringContainsString($person->id, $details);
        $this->assertStringContainsString('no_assignment', $details);
        foreach (['Erika', $this->schuleA->id, $this->schuleB->id, 'Schule Rollen'] as $never) {
            $this->assertStringNotContainsString($never, $details);
        }
    }

    public function test_commands_and_retention(): void
    {
        $run = fn (string $action, string $target, Account $by, string $op) => $this->artisan('ident:binding', ['action' => $action, 'target' => $target, '--by' => $by->id, '--order' => self::ORDER, '--operator' => $op]);
        $run('request', 'inst-a', $this->first, 'op-eins')->expectsOutputToContain('zweite Person')->assertSuccessful();
        $id = ClientBinding::query()->sole()->id;
        $run('approve', $id, $this->first, 'op-zwei')->assertFailed();
        $run('approve', $id, $this->second, 'op-zwei')->assertSuccessful();
        $this->artisan('ident:binding', ['action' => 'list', '--operator' => 'op-eins'])->expectsOutputToContain(self::CLIENT)->assertSuccessful();
        $run('end', $id, $this->second, 'op-zwei')->expectsOutputToContain('kein Token mehr')->assertSuccessful();
        $run('request', 'inst-b', $this->first, 'op-eins')->assertSuccessful();

        $this->travel(31)->days();
        $this->artisan('ident:binding', ['action' => 'maintain', '--operator' => 'planer'])->expectsOutputToContain('1 verfallen')->assertSuccessful();
        $this->travel(6)->years();
        $this->artisan('ident:binding', ['action' => 'maintain', '--operator' => 'planer'])->expectsOutputToContain('1 gelöscht, 1 gekürzt')->assertSuccessful();
        $left = ClientBinding::query()->sole();
        $this->assertSame([$id, null, null, null, null], [$left->id, $left->requested_by, $left->approved_by, $left->operator, $left->order_reference]);
        $this->assertSame(['refused' => true], $this->token('901'), 'bleibt gesperrt');
    }
}
