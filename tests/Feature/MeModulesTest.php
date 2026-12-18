<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\Organization;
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
