<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\AccountAccess;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Zitadel\AccessToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** S7 (#64): GET /api/v1/me/modules mit dem Access-Token der Person. */
final class MeModulesTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://zitadel.schule.example';

    private const AUDIENCE = '312909075211900001';

    private \OpenSSLAsymmetricKey $key;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.issuer' => self::ISSUER, 'ident.api.audience' => self::AUDIENCE]);
        Cache::flush();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->key = $key;
        $rsa = openssl_pkey_get_details($key)['rsa'];
        Http::fake([self::ISSUER.'/oauth/v2/keys' => Http::response(['keys' => [
            ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'k1', 'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])],
            ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => '312909075211900002', 'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])],
        ]])]);

        $this->org = Organization::query()->create(['name' => 'Schule A']);
        foreach (['glossary' => 'Glossar', 'registry' => 'Registry', 'codex' => 'Codex'] as $key => $name) {
            ConnectedModule::query()->create(['module_key' => $key, 'base_url' => "https://$key.schule.example",
                'signing_key' => 'geheim', 'active' => true,
                'manifest' => ['module' => $key, 'name' => $name] + ($key === 'glossary' ? ['icon' => '/icon.svg'] : [])]);
        }
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @param  array<string, mixed>  $claims */
    private function token(array $claims = [], string $kid = 'k1'): string
    {
        $claims += ['iss' => self::ISSUER, 'aud' => [self::AUDIENCE, 'client-1'], 'sub' => 'z-42', 'exp' => time() + 300];
        $head = self::b64((string) json_encode(['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT']));
        $body = self::b64((string) json_encode($claims));
        openssl_sign("$head.$body", $signature, $this->key, OPENSSL_ALGO_SHA256);

        return "$head.$body.".self::b64($signature);
    }

    private function fetchModules(?string $token, ?string $organization = null): TestResponse
    {
        $query = $organization === null ? '' : '?organization='.$organization;

        return $this->getJson('/api/v1/me/modules'.$query, $token === null ? [] : ['Authorization' => "Bearer $token"]);
    }

    /** @param  array<string, list<string>>  $roles */
    private function person(string $subject, array $roles, ?Organization $org = null): Membership
    {
        $account = Account::query()->create(['issuer' => self::ISSUER, 'subject' => $subject]);
        $m = Membership::query()->create(['account_id' => $account->id, 'organization_id' => ($org ?? $this->org)->id,
            'status' => 'confirmed', 'org_role' => 'member', 'source' => 'manual']);
        foreach ($roles as $module => $names) {
            foreach ($names as $role) {
                $m->moduleRoles()->create(['module' => $module, 'role' => $role]);
            }
        }

        return $m;
    }

    public function test_person_sees_only_modules_with_own_roles(): void
    {
        $this->person('z-42', ['glossary' => ['reader'], 'registry' => ['editor']]);
        $this->person('z-43', ['codex' => ['reader']]);

        $r = $this->fetchModules($this->token(), $this->org->id)->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertSame(['organization' => $this->org->id, 'modules' => [
            ['module' => 'glossary', 'name' => 'Glossar', 'url' => 'https://glossary.schule.example', 'icon' => 'https://glossary.schule.example/icon.svg'],
            ['module' => 'registry', 'name' => 'Registry', 'url' => 'https://registry.schule.example'],
        ]], $r->json());
        $this->assertStringNotContainsString('reader', (string) $r->getContent(), 'keine Rollen (D5)');
        $this->assertStringNotContainsString('z-43', (string) $r->getContent(), 'nichts über andere Personen');
    }

    /** #203: Mit freigegebenem Manifest zählt die wirksame Zuweisung, nicht die alte Modulrolle. */
    public function test_modules_from_assignments(): void
    {
        $registry = ConnectedModule::findByKey('registry');
        $this->assertNotNull($registry);
        $registry->forceFill(['manifest' => ['module' => 'registry', 'name' => 'Registry', 'roles' => ['reader'], 'access' => [
            'schema' => 2, 'mode' => 'organization', 'roles' => ['reader' => ['entries.read']], 'function_roles' => ['pedagogy.teacher' => ['reader']],
            'abilities' => ['entries.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
                'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization'], 'label' => 'Einträge lesen']]]]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($registry));
        $this->assertTrue($register->approve($registry, (string) $register->pending($registry)[0]->fingerprint, 'test-op'));

        $member = $this->person('z-42', ['glossary' => ['reader'], 'registry' => ['reader']]);
        $keys = fn (): array => array_column((array) $this->fetchModules($this->token(), $this->org->id)->assertOk()->json('modules'), 'module');
        $this->assertSame(['glossary'], $keys(), 'alte Modulrolle zählt nicht mehr');

        $assignment = new RoleAssignment;
        $assignment->forceFill(['organization_id' => $this->org->id, 'account_id' => $member->account_id, 'function_role' => 'pedagogy.teacher', 'scopes' => ['organization' => (string) $this->org->id],
            'state' => RoleAssignment::ACTIVE, 'valid_from' => now()->subDay(), 'requested_by' => $member->account_id, 'order_reference' => 'SCH-2026-1', 'operator' => 'test-op'])->save();
        $this->assertSame(['glossary'], $keys(), 'Schule bei keiner Instanz eingetragen: Das Token würde abgelehnt');

        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'registry-a', '--module' => 'registry', '--operator' => 'test-op',
            '--scope' => ['ident:access.state'], '--organization' => [$this->org->name]])->assertSuccessful();
        $this->assertSame(['glossary', 'registry'], $keys());

        $assignment->forceFill(['valid_until' => now()->subMinute()])->save();
        $this->assertSame(['glossary'], $keys(), 'abgelaufen');
        $assignment->forceFill(['valid_until' => null])->save();

        app(AccountAccess::class)->lock(Account::query()->findOrFail($member->account_id), 'locked');
        $this->assertSame([], $keys(), 'gesperrtes Konto');
    }

    public function test_inactive_modules_and_other_organizations_are_left_out(): void
    {
        $this->person('z-42', ['glossary' => ['reader'], 'registry' => ['reader']]);
        ConnectedModule::findByKey('registry')?->update(['active' => false]);
        $other = Organization::query()->create(['name' => 'Schule B']);

        $this->fetchModules($this->token(), $this->org->id)->assertOk()->assertJsonCount(1, 'modules')
            ->assertJsonPath('modules.0.module', 'glossary');
        $this->fetchModules($this->token(), $other->id)->assertForbidden()->assertJson(['code' => 'not_a_member']);
    }

    public function test_unconfirmed_membership_is_forbidden(): void
    {
        $account = Account::query()->create(['issuer' => self::ISSUER, 'subject' => 'z-42']);
        Membership::query()->create(['account_id' => $account->id, 'organization_id' => $this->org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'edulog']);

        $this->fetchModules($this->token(), $this->org->id)->assertForbidden()->assertJson(['code' => 'not_a_member']);
        $this->fetchModules($this->token(['sub' => 'unbekannt']), $this->org->id)->assertForbidden()->assertJson(['code' => 'not_a_member']);
    }

    public function test_invalid_tokens_are_rejected(): void
    {
        $this->person('z-42', ['glossary' => ['reader']]);
        $valid = $this->token();
        $parts = explode('.', $valid);

        $cases = [
            'ohne Token' => null,
            'kein JWT' => 'abc',
            'abgelaufen' => $this->token(['exp' => time() - 120]),
            'falscher Aussteller' => $this->token(['iss' => 'https://andere.example']),
            'falsche Zielgruppe' => $this->token(['aud' => 'anderes-projekt']),
            'unbekannter Schlüssel' => $this->token([], 'k9'),
            'verändert' => $parts[0].'.'.self::b64((string) json_encode(['iss' => self::ISSUER, 'aud' => self::AUDIENCE,
                'sub' => 'z-42', 'exp' => time() + 300, 'x' => 1])).'.'.$parts[2],
            'alg none' => self::b64('{"alg":"none","kid":"k1"}').'.'.$parts[1].'.',
        ];
        foreach ($cases as $token) {
            $this->fetchModules($token, $this->org->id)->assertUnauthorized()->assertJson(['code' => 'invalid_token']);
        }
    }

    /** #268: Zitadel vergibt Kennungen nur aus Ziffern; PHP macht daraus als Array-Schlüssel eine Ganzzahl. */
    public function test_numeric_key_id_is_accepted_fresh_and_from_cache(): void
    {
        $this->person('z-42', ['glossary' => ['reader']]);
        $kid = '312909075211900002';
        $token = $this->token([], $kid);

        $this->fetchModules($token, $this->org->id)->assertOk()->assertJsonPath('modules.0.module', 'glossary');
        $this->fetchModules($token, $this->org->id)->assertOk();
        Http::assertSentCount(1);

        $parts = explode('.', $token);
        $changed = $parts[0].'.'.self::b64((string) json_encode(['iss' => self::ISSUER, 'aud' => self::AUDIENCE, 'sub' => 'z-42', 'exp' => time() + 300, 'x' => 1]));
        foreach ([$this->token([], '312909075211900003'), $this->token(['aud' => 'anderes-projekt'], $kid), $changed.'.'.$parts[2]] as $invalid) {
            $this->fetchModules($invalid, $this->org->id)->assertUnauthorized()->assertJson(['code' => 'invalid_token']);
        }
    }

    public function test_organization_parameter_is_required(): void
    {
        $this->person('z-42', ['glossary' => ['reader']]);

        $this->fetchModules($this->token())->assertStatus(400)->assertJson(['code' => 'invalid_organization']);
        $this->fetchModules($this->token(), 'keine-uuid')->assertStatus(400);
    }

    public function test_without_audience_the_check_is_not_configured(): void
    {
        config(['ident.api.audience' => null]);

        $this->fetchModules($this->token(), $this->org->id)->assertStatus(503)->assertJson(['code' => 'token_check_not_configured']);
    }

    public function test_pem_from_jwk_matches_openssl(): void
    {
        $rsa = openssl_pkey_get_details($this->key);
        $pem = AccessToken::pem(self::b64($rsa['rsa']['n']), self::b64($rsa['rsa']['e']));

        $this->assertSame(trim($rsa['key']), trim((string) $pem));
    }
}
