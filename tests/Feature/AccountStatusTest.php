<?php

namespace Tests\Feature;

use App\Accounts\RegisterGuard;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\ModuleRole;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Bestandsabgleich `POST /api/v1/accounts/status` (#92, KONZEPT-BESTANDSABGLEICH §4.1, Auflagen R1–R8). Nur erfundene
 * Kennungen.
 */
final class AccountStatusTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example';

    private Organization $schuleA;

    private Organization $schuleB;

    private string $token;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.issuer' => self::ISSUER, 'ident.accounts_status.enabled' => true]);
        $this->connectModule('core');
        $this->connectModule('glossary');
        $this->schuleA = Organization::query()->create(['name' => 'Schule Abgleich A']);
        $this->schuleB = Organization::query()->create(['name' => 'Schule Abgleich B']);
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'core-a', '--module' => 'core',
            '--scope' => ['ident:accounts.status'], '--organization' => ['Schule Abgleich A']])->assertSuccessful();
        $instance = ModuleInstance::query()->where('name', 'core-a')->sole();
        $this->token = app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), $instance, 'test')['plain'];
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    /** @param  array<string, array{string, list<string>}>  $memberships  Organisation → [Status, Modulrollen «modul:rolle»] */
    private function person(string $subject, array $memberships = []): Account
    {
        $account = Account::query()->create(['issuer' => self::ISSUER, 'subject' => $subject]);
        foreach ($memberships as $org => [$status, $roles]) {
            $membership = Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org,
                'status' => $status, 'org_role' => 'member', 'source' => 'manual']);
            foreach ($roles as $role) {
                [$module, $name] = explode(':', $role);
                ModuleRole::query()->create(['membership_id' => $membership->id, 'module' => $module, 'role' => $name]);
            }
        }

        return $account;
    }

    /** @param  array<string, mixed>|string  $body */
    private function ask(array|string $body, ?string $token = null, string $type = 'application/json'): TestResponse
    {
        $content = is_string($body) ? $body : (string) json_encode($body);

        return $this->call('POST', '/api/v1/accounts/status', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token), 'CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json',
        ], $content);
    }

    /** @param  list<array{string, string}>  $pairs */
    private function body(array $pairs): array
    {
        return ['issuer' => self::ISSUER, 'accounts' => array_map(fn ($p) => ['subject' => $p[0], 'organization_id' => $p[1]], $pairs)];
    }

    public function test_status_per_pair_in_request_order(): void
    {
        $a = $this->schuleA->id;
        $b = $this->schuleB->id;
        $this->person('s-aktiv', [$a => [Membership::CONFIRMED, ['core:reader']]]);
        $this->person('s-ohne-core', [$a => [Membership::CONFIRMED, ['glossary:reader']]]);
        $this->person('s-vorschlag', [$a => ['proposed', ['core:reader']]]);
        // Rolle von core nur an der Zugehörigkeit in B: in A nicht zugewiesen (R2)
        $this->person('s-rolle-in-b', [$a => [Membership::CONFIRMED, []], $b => [Membership::CONFIRMED, ['core:reader']]]);
        $this->person('s-nur-b', [$b => [Membership::CONFIRMED, ['core:reader']]]);

        $r = $this->ask($this->body([['s-aktiv', $a], ['s-ohne-core', $a], ['s-vorschlag', $a], ['s-rolle-in-b', $a],
            ['s-nur-b', $a], ['s-nur-b', $b], ['s-unbekannt', $a], ['s-unbekannt', strtoupper($b)], ['s-aktiv', (string) str()->uuid()]]));

        $r->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['active', 'unassigned', 'removed', 'unassigned', 'removed', 'removed', 'unknown', 'removed', 'removed'],
            array_column($r->json('accounts'), 'status'));
        $this->assertSame(['issuer', 'state_id', 'generated_at', 'accounts'], array_keys($r->json()));
        $this->assertSame(RegisterGuard::stateId(), $r->json('state_id'));
        $this->assertStringEndsWith('Z', $r->json('generated_at'));
        $this->assertSame(['subject', 'organization_id', 'status'], array_keys($r->json('accounts.0')));

        $line = collect($this->logged)->firstWhere(1, 'ident.accounts_status');
        $this->assertSame(['pairs' => 9, 'active' => 1, 'unassigned' => 2, 'removed' => 5, 'unknown' => 1],
            array_diff_key($line[2], ['instance' => 1]));
        $this->assertStringNotContainsString('s-aktiv', (string) json_encode($this->logged), 'keine Subjekte im Protokoll');
    }

    public function test_switch_off_and_missing_token(): void
    {
        $body = $this->body([['s-1', $this->schuleA->id]]);
        $this->ask($body, 'ident_sa_'.str_repeat('x', 40))->assertStatus(401);
        config(['ident.accounts_status.enabled' => false]);
        $this->ask($body)->assertStatus(503);
        $this->ask('kein json')->assertStatus(503);   // Schalter vor der Form (R1)
    }

    public function test_invalid_requests_get_one_general_error_without_values(): void
    {
        $a = $this->schuleA->id;
        $cases = [
            'falscher Aussteller' => ['issuer' => 'https://fremd.example', 'accounts' => [['subject' => 's-geheim', 'organization_id' => $a]]],
            'doppelt' => $this->body([['s-geheim', $a], ['s-geheim', $a]]),
            'E-Mail' => $this->body([['s-geheim@schule.example', $a]]),
            'keine UUID' => $this->body([['s-geheim', 'schule-a']]),
            'Zusatzfeld' => ['issuer' => self::ISSUER, 'accounts' => [['subject' => 's-geheim', 'organization_id' => $a, 'name' => 'Lara']]],
            'zu viele' => $this->body(array_map(fn ($i) => ["s-geheim-{$i}", $a], range(1, 501))),
            'leer' => $this->body([]),
            'kaputt' => '{"issuer": "s-geheim"',
        ];
        foreach ($cases as $name => $body) {
            $r = $this->ask($body)->assertStatus(422);
            $this->assertStringNotContainsString('s-geheim', (string) $r->getContent(), $name);
            $this->assertStringNotContainsString('Lara', (string) $r->getContent(), $name);
            $this->assertNull($r->json('errors'), $name);
        }
        $this->ask($this->body([['s-geheim', $a]]), null, 'text/plain')->assertStatus(422);
        $this->assertStringNotContainsString('s-geheim', (string) json_encode($this->logged));
        $this->assertSame(9, collect($this->logged)->where(1, 'ident.accounts_status.rejected')->count(), 'abgewiesene Aufrufe protokolliert (R6)');
    }

    public function test_oversized_body_is_rejected(): void
    {
        $this->ask(str_repeat(' ', 262145))->assertStatus(413);
    }

    public function test_calls_per_hour_are_limited(): void
    {
        $body = $this->body([['s-1', $this->schuleA->id]]);
        for ($i = 0; $i < 10; $i++) {
            $this->ask($body)->assertOk();
        }
        $r = $this->ask($body)->assertStatus(429);
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
        $this->travel(61)->minutes();
        $this->ask($body)->assertOk();
    }

    public function test_pairs_per_hour_are_limited(): void
    {
        $a = $this->schuleA->id;
        $this->ask($this->body(array_map(fn ($i) => ["s-{$i}", $a], range(1, 400))))->assertOk();
        $this->ask($this->body(array_map(fn ($i) => ["t-{$i}", $a], range(1, 101))))->assertStatus(429);
        $this->ask($this->body(array_map(fn ($i) => ["t-{$i}", $a], range(1, 100))))->assertOk();
    }

    public function test_many_unknown_subjects_raise_a_warning(): void
    {
        $a = $this->schuleA->id;
        $this->ask($this->body(array_map(fn ($i) => ["s-{$i}", $a], range(1, 6))))->assertOk();

        $warning = collect($this->logged)->firstWhere(1, 'ident.accounts_status.unknown_high');
        $this->assertSame('warning', $warning[0]);
        $this->assertSame(6, $warning[2]['unknown']);
    }

    public function test_state_id_changes_after_renew(): void
    {
        $body = $this->body([['s-1', $this->schuleA->id]]);
        $before = $this->ask($body)->json('state_id');
        $this->artisan('ident:deletion-register', ['action' => 'renew-state'])->assertSuccessful();
        $this->assertNotSame($before, $this->ask($body)->json('state_id'));
    }
}
