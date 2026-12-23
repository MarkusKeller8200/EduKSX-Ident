<?php

namespace Tests\Feature;

use App\Access\AccessConfigurations;
use App\Access\AccessRegister;
use App\Models\AccessConfiguration;
use App\Models\Account;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Freigegebener Stand der Rechte am Sperrstand (#166, KONZEPT-IDENT IA10, KONZEPT-ROLLEN §8k). Nur erfundene Daten. */
final class ReleasedStateTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const ORDER = 'SCH-2026-166';

    private string $token;

    protected function setUp(): void
    {
        $this->rolesSetUp();
        $this->token = $this->moduleInstance('glossary-released', 'ident:access.state', $this->schuleA);
    }

    /** @return array<string, mixed> */
    private function state(string $query = '&released=1', ?string $context = null): array
    {
        $target = $context === null ? 'organization_id='.$this->schuleA->id : "context={$context}";

        return $this->getJson("/api/v1/access/state?{$target}{$query}", ['Authorization' => "Bearer {$this->token}"])->assertOk()->json();
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private function update(callable $change): void
    {
        $this->travel(2)->seconds();   // zuletzt freigegeben gilt, auf die Sekunde genau
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $change(self::access())]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, (string) $register->pending($this->glossary)[0]->fingerprint, 'test-op'));
    }

    private function publish(Account $by, Account $approver, bool $accept): AccessConfiguration
    {
        $service = app(AccessConfigurations::class);
        $c = $service->draft($this->schuleA, $this->glossary, [], $accept, $by, self::ORDER, 'test-op');
        $service->validate($c, self::ORDER, 'test-op');
        $service->submit($c, self::ORDER, 'test-op');
        $service->approve($c, $approver, self::ORDER, 'test-op');
        $service->publish($c, self::ORDER, 'test-op');

        return $c;
    }

    /** @param  array<string, mixed>  $access */
    private static function withComments(array $access): array
    {
        $access['abilities']['terms.comment'] = self::ability(['label' => 'Kommentieren']);
        $access['roles']['reader'][] = 'terms.comment';

        return $access;
    }

    public function test_only_on_request_and_with_the_fingerprints_of_the_core(): void
    {
        $plain = $this->state('');
        $this->assertArrayNotHasKey('released', $plain);
        $this->assertSame([], Schemas::errors('access-state', $plain, 'v2'));
        $this->assertArrayNotHasKey('released', $this->state('&released=0'));

        $state = $this->state();
        $expected = array_filter(ManifestRelease::snapshot(self::access()), fn (string $g): bool => $g[0] !== '@', ARRAY_FILTER_USE_KEY);
        $this->assertSame(['roles' => $expected], $state['released']);
        unset($state['released'], $state['generated_at'], $plain['generated_at']);
        $this->assertSame($plain, $state, 'sonst dieselbe Antwort');

        $headers = ['Authorization' => "Bearer {$this->token}"];
        $this->getJson('/api/v1/access/state?released=ja&organization_id='.$this->schuleA->id, $headers)->assertStatus(422);
        $foreign = $this->getJson('/api/v1/access/state?released=1&organization_id='.$this->schuleB->id, $headers)->assertNotFound()->json();
        $unknown = $this->getJson('/api/v1/access/state?released=1&organization_id=0193a1b2-0000-7000-8000-00000000dead', $headers)->assertNotFound()->json();
        unset($foreign['request_id'], $unknown['request_id']);
        $this->assertSame($foreign, $unknown);
    }

    public function test_a_new_right_inside_a_role_waits_and_every_release_changes_the_version(): void
    {
        [$by, $approver] = [$this->person('880', $this->schuleA), $this->person('881', $this->schuleA)];
        $first = $this->state();
        $this->update(self::withComments(...));

        $waiting = $this->state();
        $this->assertSame($first['released'], $waiting['released'], 'das neue Recht fehlt bis zur Freigabe');
        $this->assertNotSame($first['configuration_version'], $waiting['configuration_version']);

        $this->publish($by, $approver, true);
        $done = $this->state();
        $this->assertSame(ManifestRelease::snapshot(self::withComments(self::access()))['reader'], $done['released']['roles']['reader']);
        $this->assertNotSame($waiting['configuration_version'], $done['configuration_version'], 'FS3: auch innerhalb einer Modulrolle');
        $this->assertGreaterThan($waiting['security_version'], $done['security_version'], 'das Modul erfährt es');
        $this->assertSame(2, DB::table('access_changes')->where('kind', 'configuration')->count());
    }

    public function test_changed_properties_keep_the_released_fingerprint(): void
    {
        $first = $this->state();
        $this->update(function (array $access): array {
            $access['abilities']['terms.read']['step_up'] = true;

            return $access;
        });

        $this->assertSame($first['released'], $this->state()['released'], 'der Core erkennt so die Abweichung');
    }

    public function test_empty_roles_are_objects_and_a_module_without_manifest_releases_nothing(): void
    {
        $this->update(function (array $access): array {
            $access['roles']['member'] = [];
            $access['access_role'] = 'member';

            return $access;
        });
        $by = $this->person('882', $this->schuleA);
        $this->publish($by, $this->person('883', $this->schuleA), true);
        $raw = (string) $this->getJson('/api/v1/access/state?released=1&organization_id='.$this->schuleA->id, ['Authorization' => "Bearer {$this->token}"])->getContent();
        $this->assertStringContainsString('"member":{}', $raw);

        DB::table('access_configurations')->delete();
        DB::table('module_access_manifests')->update(['approved_at' => null]);
        $raw = (string) $this->getJson('/api/v1/access/state?released=1&organization_id='.$this->schuleA->id, ['Authorization' => "Bearer {$this->token}"])->getContent();
        $this->assertStringContainsString('"configuration_version":"none"', $raw);
        $this->assertStringContainsString('"released":{"roles":{}}', $raw);
    }

    public function test_platform_roles_are_released_by_the_operator_and_only_in_their_context(): void
    {
        $this->update(function (array $access): array {
            $access['mode'] = 'hybrid';
            $access['abilities'] = array_map(fn (array $a): array => [...$a, 'context' => 'organization'], $access['abilities']);
            $access['abilities']['rights.manage'] = self::ability(['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true,
                'inheritable' => false, 'delegable' => false, 'category' => 'access', 'label' => 'Rechte verwalten']);
            $access['roles']['platform_admin'] = ['rights.manage'];

            return $access;
        });

        $platform = $this->state('&released=1', 'platform');
        $this->assertSame(['platform_admin'], array_keys($platform['released']['roles']));
        $this->assertSame(['rights.manage'], array_keys($platform['released']['roles']['platform_admin']));
        $this->assertArrayNotHasKey('platform_admin', $this->state()['released']['roles']);
    }

    public function test_the_log_only_notes_that_the_state_was_requested(): void
    {
        Log::spy();
        $this->state();
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c): bool => $m === 'ident.access_state' && $c['released'] === true
            && ! str_contains((string) json_encode($c), 'terms.read'))->once();
    }
}
