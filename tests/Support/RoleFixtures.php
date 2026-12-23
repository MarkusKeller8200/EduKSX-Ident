<?php

namespace Tests\Support;

use App\Access\AccessRegister;
use App\Access\RoleAssignments;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\ClientPermit;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Zitadel\SignatureVerifier;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessManifest;
use Illuminate\Testing\TestResponse;

/** Zwei Schulen, ein angebundenes Modul mit freigegebenem Manifest und Helfer für Zuweisungen. Nur erfundene Daten. */
trait RoleFixtures
{
    private const ISSUER = 'https://ident.example';

    private Organization $schuleA;

    private Organization $schuleB;

    private ConnectedModule $glossary;

    private int $sequence = 0;

    /** Fester Ausgangspunkt: jede Signatur hat einen eigenen Zeitstempel, auch wenn die Uhr weiterläuft (#54). */
    private ?int $signedFrom = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.issuer' => self::ISSUER, 'ident.signing_keys' => ['claims' => 'k-claims', 'intent' => 'k-intent', 'events' => 'k-events']]);
        $this->schuleA = Organization::query()->create(['name' => 'Schule Rollen A']);
        $this->schuleB = Organization::query()->create(['name' => 'Schule Rollen B']);
        $this->glossary = $this->connectModule('glossary', ['reader'], ['ident.access.changed']);
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => self::access()], 'oidc_client_id' => 'client-glossary'])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, (string) $register->pending($this->glossary)[0]->fingerprint, 'test-op'));
    }

    /** @param  array<string, mixed>  $override */
    private static function ability(array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'class'],
            'label' => 'Begriffe lesen',
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function access(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'terms.read' => self::ability(),
                'terms.export_sensitive' => self::ability(['inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                    'sensitive' => true, 'approval' => true, 'step_up' => true, 'expiry_required' => true,
                    'scope_types' => ['organization'], 'label' => 'Besonders schützenswerte Begriffe exportieren']),
            ],
            'roles' => ['reader' => ['terms.read'], 'exporter' => ['terms.export_sensitive']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'administration.clerk' => ['exporter'], 'org_admin' => ['reader']],
        ];
    }

    private function person(string $subject, Organization ...$organizations): Account
    {
        $account = Account::query()->create(['issuer' => self::ISSUER, 'subject' => $subject, 'display_name' => 'Erika Muster']);
        foreach ($organizations as $organization) {
            Membership::query()->create(['account_id' => $account->id, 'organization_id' => $organization->id,
                'status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'manual']);
        }

        return $account;
    }

    /** @param  array<string, string>|null  $scopes */
    private function grant(Account $account, string $role, Account $by, ?array $scopes = null, ?Organization $organization = null, ?DateTimeImmutable $until = null): RoleAssignment
    {
        $organization ??= $this->schuleA;

        return app(RoleAssignments::class)->request($organization, $account, $role, $scopes ?? ['organization' => (string) $organization->id],
            new DateTimeImmutable('-1 hour'), $until, null, $by, 'SCH-2026-1', 'test-op');
    }

    private function moduleInstance(string $name, string $scope, Organization ...$organizations): string
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => [$scope], '--organization' => array_map(fn (Organization $o) => $o->name, $organizations)])->assertSuccessful();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), ModuleInstance::query()->where('name', $name)->sole(), 'test')['plain'];
    }

    /** Vermerk «nur Anmeldung» (#170): Damit kommt auch ein Token ohne Rollen, dessen Inhalt ein Test prüfen will. */
    private function loginOnly(string $client = 'client-glossary'): void
    {
        ClientPermit::query()->create(['client_id' => $client, 'kind' => ClientPermit::LOGIN_ONLY, 'order_reference' => 'SCH-2026-1', 'operator' => 'test-op']);
    }

    /** @param  array<string, mixed>  $body */
    private function claims(array $body): TestResponse
    {
        $json = (string) json_encode($body);

        return $this->call('POST', '/api/v1/zitadel/claims', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, 'k-claims', ($this->signedFrom ??= time()) - (++$this->sequence)),
        ], $json);
    }

    /** @return array<string, mixed> */
    private static function appended(TestResponse $response): array
    {
        $out = [];
        foreach ((array) $response->json('append_claims') as $claim) {
            $out[$claim['key']] = $claim['value'];
        }

        return $out;
    }

    /** Fassung mit einer Plattformrolle freigeben. */
    private function hybridManifest(): void
    {
        $access = self::access();
        $access['mode'] = 'hybrid';
        $access['abilities'] = array_map(fn (array $a): array => [...$a, 'context' => 'organization'], $access['abilities']);
        $access['abilities']['rights.manage'] = self::ability(['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true,
            'inheritable' => false, 'delegable' => false, 'category' => 'access', 'label' => 'Rechte verwalten']);
        $access['roles']['platform_admin'] = ['rights.manage'];
        $this->approveAccess($access);
    }

    /** @param  array<string, mixed>  $access */
    private function approveAccess(array $access): void
    {
        $this->travel(2)->seconds();   // zuletzt freigegeben gilt, auf die Sekunde genau
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->glossary));
        $this->assertTrue($register->approve($this->glossary, AccessManifest::fingerprint($access), 'test-op'));
    }
}
