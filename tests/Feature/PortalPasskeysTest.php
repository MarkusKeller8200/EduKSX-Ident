<?php

namespace Tests\Feature;

use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Passkeys\PasskeyPolicies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Passkey-Pflicht im Portal der Schule (#262, KONZEPT-ANMELDUNG PD4, PD5, PD8). Nur erfundene Daten. */
final class PortalPasskeysTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    private const PAGE = '/portal/schule/passkey-pflicht';

    public function test_the_school_sees_which_modules_do_not_enforce(): void
    {
        $this->moduleInstance('wissen-a', $this->schuleA);
        $this->moduleInstance('wissen-b', $this->schuleB);   // einer anderen Schule: erscheint nie
        $this->signIn($this->anna);
        foreach (['on' => 'on', 'ready' => 'ready', 'off' => 'off', null => 'none'] as $value => $state) {
            $this->travel(2)->minutes();
            $this->manifest($value === '' ? null : ['passkey_enforcement' => $value]);
            $this->page(self::PAGE, 'school/passkeys', fn (AssertableInertia $p) => $p->has('instances', 1)->where('instances.0.name', 'wissen-a')->where('instances.0.state', $state)
                ->where('instances.0.unreachable', false)->where('active', false));
        }
        // höchstens einmal je Minute, dann gilt der gespeicherte Stand; nicht erreichbar heisst nicht «durchgesetzt»
        $this->manifest(['passkey_enforcement' => 'on']);
        $this->page(self::PAGE, 'school/passkeys', fn (AssertableInertia $p) => $p->where('instances.0.state', 'none'));
        Http::assertNothingSent();
        $this->travel(2)->minutes();
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('keine Verbindung'));
        $this->page(self::PAGE, 'school/passkeys', fn (AssertableInertia $p) => $p->where('instances.0.state', 'none')->where('instances.0.unreachable', true));
    }

    public function test_reading_again_is_for_admins_and_logged(): void
    {
        $instance = $this->moduleInstance('wissen-a', $this->schuleA);
        $auditor = $this->staff('nora', 'Nora Nurlesen', $this->schuleA);
        $this->install($auditor, 'governance.auditor');
        $this->signIn($auditor);
        $this->post(self::PAGE.'/lesen')->assertForbidden();
        $this->signIn($this->anna);
        $this->manifest(['passkey_enforcement' => 'on']);
        $this->post(self::PAGE.'/lesen')->assertRedirect()->assertSessionHas('success');
        $this->assertSame('on', $instance->refresh()->passkey_state);
        $this->assertSame(['instances' => 1], json_decode((string) DB::table('security_events')->where('action', 'ident.portal.passkey.refreshed')->value('details'), true));
    }

    public function test_switching_on_needs_the_confirmation_and_logs_only_instances(): void
    {
        config(['ident.passkeys.trial_passed' => true]);
        $instance = $this->moduleInstance('wissen-a', $this->schuleA);
        $this->signIn($this->anna);
        $this->manifest(['passkey_enforcement' => 'off']);
        $arguments = ['action' => 'enable', '--org' => $this->schuleA->id, '--grace' => 30, '--ready' => true, '--informed' => true, '--order' => 'SCH-2027-1', '--operator' => 'op-1'];
        $this->artisan('ident:passkey', $arguments)->expectsOutputToContain('PD5')->assertFailed();
        $this->artisan('ident:passkey', [...$arguments, '--accept-modules' => true])->assertSuccessful();
        $details = (string) DB::table('security_events')->where('action', 'ident.passkey_duty.enabled')->value('details');
        $this->assertSame([$instance->id], json_decode($details, true)['not_enforcing']);
        $this->assertStringNotContainsString((string) $this->anna->id, $details);
        $this->page(self::PAGE, 'school/passkeys', fn (AssertableInertia $p) => $p->where('active', true)->where('since', now()->setTimezone('Europe/Zurich')->toDateString()));
        $this->assertCount(1, app(PasskeyPolicies::class)->notEnforcing($this->schuleA));
    }

    private function moduleInstance(string $name, Organization $organization): ModuleInstance
    {
        return app(ModuleInstances::class)->add(new OperatorActor('test-op'), $this->glossary, $name, ['ident:access.state'], [$organization]);
    }

    /** @param  array<string, string>|null  $auth */
    private function manifest(?array $auth): void
    {
        $manifest = ['manifest_version' => '1', 'module' => 'glossary', 'name' => 'EduKSX Glossary', 'version' => '1.0.0', 'operation_mode' => 'central', 'api_versions' => ['v1'],
            'standards' => ['db' => '1.2.1', 'api' => '1.1.1'], 'urls' => ['up' => '/up', 'health' => '/health'], 'roles' => ['reader'], 'events_consumed' => ['ident.access.changed'], ...($auth === null ? [] : ['auth' => $auth])];
        Http::swap(new Factory);
        Http::fake(['*' => Http::response($manifest)]);
    }
}
