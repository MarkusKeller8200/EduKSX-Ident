<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateInstance;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\ModuleInstance;
use App\Models\Organization;
use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dienst-Tokens je Instanz und Zuordnung Instanz zu Organisation (#91, Bestandsabgleich BA5, BA9). Nur erfundene Werte.
 */
final class ModuleInstancesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $schuleA;

    private Organization $schuleB;

    protected function setUp(): void
    {
        parent::setUp();
        // Prüfpfad nur für den Test: zeigt Instanz und Organisationen aus dem Token
        Route::middleware(['eduksx.service-token:ident:accounts.status', 'ident.instance'])
            ->get('api/v1/__instanz_test', function (Request $request) {
                $instance = AuthenticateInstance::of($request);

                return ['instance' => $instance->name, 'module' => $instance->module->module_key,
                    'organizations' => $instance->organizationIds()];
            });
        $this->connectModule('core');
        $this->schuleA = Organization::query()->create(['name' => 'Schule Instanz A']);
        $this->schuleB = Organization::query()->create(['name' => 'Schule Instanz B']);
    }

    /** Instanz anlegen und ein Token ausstellen, wie es die Betreiberperson tut. */
    private function instanceWithToken(string $name = 'core-a', string $org = 'Schule Instanz A'): string
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => 'core',
            '--scope' => ['ident:accounts.status'], '--organization' => [$org]])->assertSuccessful();

        return $this->issue($name);
    }

    private function issue(string $name): string
    {
        $instance = ModuleInstance::query()->where('name', $name)->sole();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), $instance, 'test')['plain'];
    }

    private function request(?string $token): TestResponse
    {
        return $this->getJson('api/v1/__instanz_test', $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
    }

    public function test_token_sees_only_organizations_of_its_instance(): void
    {
        $a = $this->instanceWithToken('core-a', 'Schule Instanz A');
        $b = $this->instanceWithToken('core-b', 'Schule Instanz B');
        $this->assertStringStartsWith('ident_sa_', $a);

        $this->request($a)->assertOk()->assertExactJson(['instance' => 'core-a', 'module' => 'core', 'organizations' => [$this->schuleA->id]]);
        $this->request($b)->assertOk()->assertJsonPath('organizations', [$this->schuleB->id]);

        // Parameter der Anfrage ändern nichts (D4)
        $this->getJson('api/v1/__instanz_test?instance=core-b&organization='.$this->schuleB->id, ['Authorization' => "Bearer {$a}"])
            ->assertJsonPath('organizations', [$this->schuleA->id]);
    }

    public function test_rejects_missing_unknown_revoked_and_disabled_tokens(): void
    {
        $token = $this->instanceWithToken();
        $this->assertStringContainsString('no-store', (string) $this->request(null)->assertStatus(401)->headers->get('Cache-Control'));
        $this->request('ident_sa_'.str_repeat('x', 40))->assertStatus(401);

        $this->artisan('ident:instance', ['action' => 'disable', 'instance' => 'core-a'])->assertSuccessful();
        $this->request($token)->assertStatus(401);
        $this->artisan('ident:instance', ['action' => 'enable', 'instance' => 'core-a'])->assertSuccessful();
        $this->request($token)->assertOk();

        $id = ServiceAccountToken::query()->sole()->id;
        $this->artisan('ident:instance', ['action' => 'revoke-token', 'instance' => $id])->assertSuccessful();
        $this->request($token)->assertStatus(401);
    }

    public function test_expired_token_and_inactive_module_are_rejected(): void
    {
        $token = $this->instanceWithToken();
        $this->travel(91)->days();
        $this->request($token)->assertStatus(401);
        $this->travelBack();

        $fresh = $this->issue('core-a');
        ModuleInstance::query()->sole()->module->update(['active' => false]);
        $this->request($fresh)->assertStatus(401)->assertDontSee('inaktiv');
        $this->assertSame('denied', ServiceAccountAudit::query()->where('action', 'instance.used')->sole()->result);
    }

    public function test_missing_scope_gives_403(): void
    {
        config(['eduksx.service_accounts.scopes' => ['ident:accounts.status' => 'x', 'ident:other.read' => 'y'],
            'eduksx.service_accounts.scope_abilities' => ['ident:accounts.status' => ['ident.operate'], 'ident:other.read' => ['ident.operate']]]);
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'core-x', '--module' => 'core',
            '--scope' => ['ident:other.read']])->assertSuccessful();

        $this->request($this->issue('core-x'))->assertStatus(403);
    }

    public function test_rotation_with_overlap(): void
    {
        $old = $this->instanceWithToken();
        $new = $this->issue('core-a');
        $this->request($old)->assertOk();
        $this->request($new)->assertOk();

        $oldId = ServiceAccountToken::query()->where('token_hash', hash('sha256', $old))->sole()->id;
        $this->artisan('ident:instance', ['action' => 'revoke-token', 'instance' => $oldId])->assertSuccessful();
        $this->request($old)->assertStatus(401);
        $this->request($new)->assertOk();
    }

    public function test_assignment_and_deleted_organization(): void
    {
        $token = $this->instanceWithToken();
        $this->artisan('ident:instance', ['action' => 'assign', 'instance' => 'core-a', 'organization' => 'Schule Instanz B'])->assertSuccessful();
        $this->assertEqualsCanonicalizing([$this->schuleA->id, $this->schuleB->id], $this->request($token)->json('organizations'));

        $this->artisan('ident:instance', ['action' => 'unassign', 'instance' => 'core-a', 'organization' => $this->schuleA->id])->assertSuccessful();
        $this->assertSame(['instance.assigned', 'instance.unassigned'], ServiceAccountAudit::query()
            ->whereIn('action', ['instance.assigned', 'instance.unassigned'])->orderBy('id')->pluck('action')->all());
        Organization::query()->whereKey($this->schuleB->id)->delete();
        $this->request($token)->assertOk()->assertJsonPath('organizations', []);
    }

    public function test_operator_is_actor_and_only_operator_may_manage(): void
    {
        $this->instanceWithToken();
        $audit = ServiceAccountAudit::query()->where('action', 'service.created')->sole();
        $this->assertSame('operator:test-op', $audit->actor_id);
        $this->assertSame('ok', $audit->result);

        // das Recht gilt nie für Konten aus der Anmeldung oder ohne Person
        $this->assertTrue(Gate::forUser(new OperatorActor('mk'))->allows('ident.operate'));
        $this->assertFalse(Gate::forUser(new Account)->allows('ident.operate'));
        $this->assertFalse(Gate::allows('ident.operate'));

        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'core-b', '--module' => 'core',
            '--scope' => ['ident:accounts.status'], '--operator' => 'x'])->assertExitCode(2);   // ungültiges Kürzel
    }

    public function test_token_only_interactive_and_remove(): void
    {
        $this->instanceWithToken();
        $this->artisan('ident:instance', ['action' => 'token', 'instance' => 'core-a', '--no-interaction' => true])
            ->expectsOutputToContain('nur interaktiv')->assertFailed();
        $this->artisan('ident:instance', ['action' => 'token', 'instance' => 'core-a', '--label' => 'Anna Muster'])
            ->expectsOutputToContain('nur technisch')->assertFailed();
        $this->artisan('ident:instance', ['action' => 'token', 'instance' => 'core-a', '--days' => 30, '--label' => '2027-01'])
            ->expectsOutputToContain('Geheimnis')->assertSuccessful();
        $this->assertSame(2, ServiceAccountToken::query()->whereNull('revoked_at')->count());

        $this->artisan('ident:instance', ['action' => 'remove', 'instance' => 'core-a'])
            ->expectsConfirmation('Instanz «core-a» entfernen und alle Tokens widerrufen?', 'yes')->assertSuccessful();
        $this->assertSame(0, ModuleInstance::query()->count());
        $this->assertSame(0, ServiceAccountToken::query()->whereNull('revoked_at')->count());
    }

    public function test_list_and_show(): void
    {
        $this->instanceWithToken();
        $this->artisan('ident:instance', ['action' => 'list'])->expectsOutputToContain('core-a')->assertSuccessful();
        $this->artisan('ident:instance', ['action' => 'show', 'instance' => 'core-a'])->expectsOutputToContain('Schule Instanz A')->assertSuccessful();
        $this->artisan('ident:instance', ['action' => 'show', 'instance' => 'gibt-es-nicht'])->assertFailed();
        $this->artisan('ident:instance', ['action' => 'revoke-token', 'instance' => 'keine-uuid'])->assertFailed();
    }

    public function test_old_accounts_go_daily_and_the_log_only_by_the_core(): void
    {
        $this->instanceWithToken('core-a');
        $this->instanceWithToken('core-b');
        $this->artisan('ident:instance', ['action' => 'remove', 'instance' => 'core-b'])
            ->expectsConfirmation('Instanz «core-b» entfernen und alle Tokens widerrufen?', 'yes')->assertSuccessful();
        app(ModuleInstances::class)->assign(new OperatorActor('test-op'), ModuleInstance::query()->where('name', 'core-a')->sole(), $this->schuleB);
        $entries = ServiceAccountAudit::query()->count();
        $this->travel(366)->days();
        $this->artisan('ident:instance', ['action' => 'prune-audit'])->assertSuccessful();
        $this->assertSame(1, ServiceAccount::query()->count());   // nur noch das Servicekonto der bestehenden Instanz
        $this->assertSame($entries, ServiceAccountAudit::query()->count(), 'das Protokoll löscht nur der Core (#243)');

        ServiceAccessLog::prune();
        $this->assertSame(0, ServiceAccountAudit::query()->where('action', 'like', 'instance.%')->count(), 'eigene Einträge nach 12 Monaten');
        $this->assertGreaterThan(0, ServiceAccountAudit::query()->where('action', 'token.created')->count(), 'Verwaltung wie Rollenentscheide');
        $this->travel(6)->years();
        ServiceAccessLog::prune();
        $this->assertSame(0, ServiceAccountAudit::query()->where('action', 'token.created')->count());
    }
}
