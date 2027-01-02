<?php

namespace Tests\Feature;

use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Liste der wählbaren Schulgemeinden für die Registry (#244, KONZEPT-IDENT IA17, UT17). Nur erfundene Daten. */
final class TransitionOrganizationsTest extends TestCase
{
    use PortalFixtures { setUp as portal; }
    use RefreshDatabase;

    private const URL = '/api/v1/transition-organizations';

    private const PAGE = '/portal/schule/uebertritt-liste';

    private string $token;

    protected function setUp(): void
    {
        $this->portal();
        config(['ident.transitions.enabled' => true]);
        ConnectedModule::query()->firstOrCreate(['module_key' => 'registry'], ['name' => 'Registry', 'base_url' => 'https://registry.example', 'signing_key' => 'x', 'active' => true]);
        $this->token = $this->issue('registry-a', $this->schuleA);
    }

    private function issue(string $name, Organization $organization): string
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => 'registry', '--operator' => 'test-op',
            '--scope' => [ModuleInstances::ORGANIZATIONS], '--organization' => [$organization->name]])->assertSuccessful();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), ModuleInstance::query()->where('name', $name)->sole(), 'test')['plain'];
    }

    private function list(?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson(self::URL, ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /** @param  array<string, mixed>  $override */
    private function municipality(string $name, array $override = []): Organization
    {
        return Organization::query()->create([...['name' => $name, 'kind' => Organization::MUNICIPALITY, 'portal_enabled_at' => now(), 'transition_listed_at' => now()], ...$override]);
    }

    /** @return list<string> */
    private function outcomes(): array
    {
        return DB::table('security_events')->where('action', 'ident.transition_organizations')->orderBy('id')->pluck('details')
            ->map(fn (mixed $d): string => (string) json_decode((string) $d, true)['outcome'])->all();
    }

    public function test_only_consenting_municipalities_with_id_and_name(): void
    {
        $this->schuleA->update(['kind' => Organization::MUNICIPALITY, 'transition_listed_at' => now()]);   // die eigene fehlt immer
        $b = $this->municipality('Schulgemeinde Birkental');
        $a = $this->municipality('Schulgemeinde Ahornau');
        $this->municipality('Ohne Zustimmung', ['transition_listed_at' => null]);
        $this->municipality('Gesperrt', ['portal_enabled_at' => null]);
        $this->municipality('Andere Art', ['kind' => null]);

        $response = $this->list()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $body = $response->json();
        $this->assertSame(['organization_id', 'generated_at', 'organizations'], array_keys($body));
        $this->assertSame(strtolower($this->schuleA->id), $body['organization_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $body['generated_at']);
        $this->assertSame([['id' => strtolower($a->id), 'name' => $a->name], ['id' => strtolower($b->id), 'name' => $b->name]], $body['organizations']);
        $event = DB::table('security_events')->where('action', 'ident.transition_organizations')->sole();
        $this->assertSame(strtolower($this->schuleA->id), strtolower((string) $event->organization_id));
        $this->assertSame(['ok'], $this->outcomes());
    }

    public function test_never_shortened_and_limited_per_day(): void
    {
        $row = fn (int $n): array => ['id' => (string) Str::uuid7(), 'name' => "Schulgemeinde {$n}", 'kind' => Organization::MUNICIPALITY, 'portal_enabled_at' => now(),
            'transition_listed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        foreach (array_chunk(range(1, 1000), 100) as $chunk) {
            DB::table('organizations')->insert(array_map($row, $chunk));
        }
        $this->list()->assertOk()->assertJsonCount(1000, 'organizations');
        DB::table('organizations')->insert($row(1001));
        $this->list()->assertStatus(503);
        config(['ident.transitions.organizations_per_day' => 2]);
        $this->list()->assertTooManyRequests()->assertHeader('Retry-After');
        $this->list()->assertTooManyRequests();
        $this->assertSame(['ok', 'too_large', 'too_many'], $this->outcomes());   // 429 zusammengefasst
    }

    public function test_only_the_registry_for_one_organization(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $add = fn (string $module, array $scopes): array => ['action' => 'add', 'instance' => 'neu-x', '--module' => $module, '--operator' => 'test-op', '--scope' => $scopes, '--organization' => [$this->schuleA->name]];
        ConnectedModule::query()->create(['module_key' => 'anderes', 'name' => 'Anderes', 'base_url' => 'https://anderes.example', 'signing_key' => 'x', 'active' => true]);
        $this->artisan('ident:instance', $add('anderes', [ModuleInstances::ORGANIZATIONS]))->assertFailed();
        $this->artisan('ident:instance', $add('registry', [ModuleInstances::ORGANIZATIONS, 'ident:transitions.assign']))->assertFailed();
        ModuleInstance::query()->where('name', 'registry-a')->sole()->organizations()->attach($this->schuleB->id, ['created_at' => now()]);
        $this->list()->assertForbidden();
        $this->assertSame(['organization_unclear'], $this->outcomes());
        config(['ident.transitions.enabled' => false]);
        $this->list()->assertStatus(503);
    }

    public function test_an_admin_grants_and_revokes_with_a_fresh_passkey(): void
    {
        $reader = $this->issue('registry-b', $this->schuleB);
        $this->signIn($this->anna);
        $this->page(self::PAGE, 'school/transition-list', fn (AssertableInertia $p) => $p->where('municipality', false)->where('since', null));
        $this->post(self::PAGE, ['listed' => true])->assertSessionHas('error');
        $this->schuleA->update(['kind' => Organization::MUNICIPALITY]);
        $this->page(self::PAGE, 'school/transition-list', fn (AssertableInertia $p) => $p->where('municipality', true)->where('organization.name', $this->schuleA->name)->where('since', null));
        $this->list($reader)->assertJsonCount(0, 'organizations');

        $this->post(self::PAGE, ['listed' => true])->assertSessionHas('success');
        $this->list($reader)->assertJsonPath('organizations.0.id', strtolower($this->schuleA->id));
        $this->post(self::PAGE, ['listed' => true]);   // nochmals: kein zweiter Eintrag
        $this->post(self::PAGE, ['listed' => false])->assertSessionHas('success');
        $this->list($reader)->assertJsonCount(0, 'organizations');
        foreach (['granted', 'revoked'] as $step) {
            $this->assertSame(1, DB::table('security_events')->where('action', "ident.portal.transition_list.{$step}")->count());
        }

        $this->travel(2)->hours();
        $this->post(self::PAGE, ['listed' => true]);
        $this->assertNull($this->schuleA->refresh()->transition_listed_at);
    }

    public function test_another_kind_ends_the_consent(): void
    {
        $this->schuleA->update(['kind' => Organization::MUNICIPALITY, 'transition_listed_at' => now()]);
        $this->operators("op-a:{$this->anna->id}");
        $this->signIn($this->anna);
        $url = "/portal/betrieb/schulen/{$this->schuleA->id}";
        $this->post($url, ['name' => $this->schuleA->name])->assertSessionHas('success');
        $this->assertNotNull($this->schuleA->refresh()->transition_listed_at);
        $this->post($url, ['name' => $this->schuleA->name, 'kind' => null])->assertSessionHas('success');
        $this->assertNull($this->schuleA->refresh()->transition_listed_at);
        $this->assertSame(1, DB::table('security_events')->where('action', 'ident.organization.unlisted')->count());
        $this->post($url, ['name' => $this->schuleA->name, 'kind' => 'municipality'])->assertSessionHas('success');
        $this->assertNull($this->schuleA->refresh()->transition_listed_at);
        $this->post($url, ['name' => 'Schule <b>'])->assertSessionHasErrors('name');
    }
}
