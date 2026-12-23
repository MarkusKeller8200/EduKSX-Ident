<?php

namespace Tests\Feature;

use App\Claims\TokenRefused;
use App\Instances\LoginServiceClients;
use App\Instances\ModuleInstances;
use App\Instances\UnlistedClients;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\LoginServiceClient;
use App\Models\ModuleInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Anwendungen ohne Eintrag und Anwendungen des Anmeldedienstes (#174, KONZEPT-ANMELDUNG §4b OA10). Nur erfundene Daten. */
final class UnlistedClientsTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const CONSOLE = '300000000000000001@erprobung';

    private Account $first;

    private Account $second;

    protected function setUp(): void
    {
        $this->rolesSetUp();
        config(['ident.unlisted_clients' => 'refuse']);
        $this->first = $this->person('970');
        $this->second = $this->person('971');
    }

    private function token(?string $client, string $subject = '972'): TestResponse
    {
        return $this->claims(['function' => 'function/preuserinfo', 'user' => ['id' => $subject], 'userinfo' => ['sub' => $subject, 'name' => 'Erika Muster'],
            ...($client === null ? [] : ['application' => ['client_id' => $client]])])->assertOk();
    }

    /** @param  array<string, mixed>  $options */
    private function login(string $action, Account $by, string $operator = 'op-1', array $options = [], string $client = self::CONSOLE): int
    {
        return $this->artisan('ident:login-client', ['action' => $action, 'client' => $client, '--by' => $by->id, '--order' => 'BET-2026-174', '--operator' => $operator,
            ...($action === 'request' ? ['--label' => 'Verwaltung', '--purpose' => 'Anmeldedienst verwalten'] : []), ...$options])->run();
    }

    public function test_without_an_entry_there_is_no_token_and_no_trace_of_the_person(): void
    {
        $this->person('972', $this->schuleA);
        $before = DB::table('security_events')->count();
        foreach (['client-fremd', 'client-fremd', null] as $client) {
            $this->token($client)->assertExactJson(['forwardedStatusCode' => 403, 'forwardedErrorMessage' => TokenRefused::MESSAGE]);
        }
        $this->token('client-fremd', '999')->assertJsonPath('forwardedStatusCode', 403);

        $this->assertSame($before, DB::table('security_events')->count());
        $rows = DB::table('unlisted_client_requests')->orderByDesc('requests')->get();
        $this->assertSame([['client-fremd', 3], [UnlistedClients::UNKNOWN, 1]], $rows->map(fn (object $r): array => [$r->client_id, (int) $r->requests])->all());
        $this->assertSame(['client_id', 'day', 'requests'], array_keys((array) $rows[0]), 'keine Uhrzeit, kein Gerät, keine Person');
        $this->artisan('ident:login-client', ['action' => 'unlisted'])->expectsOutputToContain('client-fremd')->assertSuccessful();
    }

    public function test_reporting_only_gives_no_schools_or_roles_and_ends_with_the_release(): void
    {
        config(['ident.unlisted_clients' => 'report', 'ident.version' => '0.4.0-beta.8']);
        $this->person('972', $this->schuleA);
        $claims = self::appended($this->token('client-fremd'));
        $this->assertSame([[], []], [$claims['eduksx_orgs'], (array) $claims['eduksx_roles']]);
        $this->assertDatabaseHas('unlisted_client_requests', ['client_id' => 'client-fremd', 'requests' => 1]);

        foreach (['0.4.0', '0.5.0-beta.1', ''] as $version) {
            config(['ident.version' => $version]);
            $this->token('client-fremd')->assertJsonPath('forwardedStatusCode', 403);
        }
    }

    public function test_the_version_comes_from_the_file(): void
    {
        $this->assertSame(trim((string) file_get_contents(base_path('VERSION'))), config('ident.version'));
        $this->assertNotSame('', config('ident.version'));
    }

    public function test_an_application_of_the_login_service_needs_two_people_and_never_gets_roles(): void
    {
        $this->person('972', $this->schuleA);
        $this->assertSame(0, $this->login('request', $this->first));
        $this->token(self::CONSOLE)->assertJsonPath('forwardedStatusCode', 403);
        $this->assertSame(1, $this->login('confirm', $this->first, 'op-2'), 'gleiches Konto');
        $this->assertSame(1, $this->login('confirm', $this->second, 'OP-1'), 'gleiches Kürzel');
        $this->assertSame(0, $this->login('confirm', $this->second, 'op-2'));
        $this->token(self::CONSOLE)->assertExactJson(['append_claims' => []]);

        $this->assertSame(0, $this->login('remove', $this->second, 'op-2'));
        $this->token(self::CONSOLE)->assertExactJson(['append_claims' => []]);
        $this->assertSame(1, $this->login('confirm', $this->second, 'op-1'));
        $this->assertSame(0, $this->login('confirm', $this->first, 'op-1'));
        $this->token(self::CONSOLE)->assertJsonPath('forwardedStatusCode', 403);
        $this->assertSame(['requested', 'confirm', 'confirm', 'added', 'removal_requested', 'confirm', 'removed'],
            DB::table('security_events')->where('action', 'like', 'ident.login_client.%')->orderBy('id')->pluck('action')->map(fn (string $a): string => substr($a, 19))->all());
    }

    public function test_a_module_is_never_on_the_list_and_the_list_never_a_module(): void
    {
        ConnectedModule::query()->where('module_key', 'glossary')->sole()->forceFill(['oidc_client_id' => 'client-glossary'])->save();
        $this->assertSame(1, $this->login('request', $this->first, client: 'client-glossary'));
        $this->assertSame(0, $this->login('request', $this->first));
        $this->artisan('ident:module', ['action' => 'set-client', 'module' => 'glossary', '--client-id' => self::CONSOLE, '--operator' => 'op-1'])->assertFailed();
        $this->moduleInstance('glossary-listed', 'ident:access.state', $this->schuleA);
        $instance = ModuleInstance::query()->where('name', 'glossary-listed')->sole();
        try {
            app(ModuleInstances::class)->configure($instance, null, self::CONSOLE);
            $this->fail('gehört zum Anmeldedienst');
        } catch (InvalidArgumentException) {
            $this->assertNull($instance->refresh()->oidc_client_id);
        }
        $this->assertSame(0, app(LoginServiceClients::class)->listedModules());
        $instance->forceFill(['oidc_client_id' => self::CONSOLE])->save();
        $this->assertSame(1, app(LoginServiceClients::class)->listedModules());
        $this->assertSame(1, $this->login('request', $this->first, options: ['--label' => ''], client: 'client-neu'));
        $this->assertSame(1, $this->login('request', $this->first, options: ['--purpose' => 'fragen an erika@schule.example'], client: 'client-neu'));
    }

    public function test_requests_expire_and_can_be_rejected_and_old_numbers_are_deleted(): void
    {
        $this->login('request', $this->first);
        $this->login('confirm', $this->second, 'op-2');
        $this->login('remove', $this->first);
        $this->login('request', $this->first, client: 'client-portal');
        $this->login('request', $this->first, client: 'client-login');
        $this->assertSame(0, $this->login('reject', $this->second, 'op-2', client: 'client-login'));
        $this->assertSame(1, $this->login('reject', $this->second, 'op-2', client: 'client-login'));
        $this->token('client-fremd');

        $this->travel(31)->days();
        $this->assertSame(1, $this->login('confirm', $this->second, 'op-2'), 'verfallen');
        $this->artisan('ident:login-client', ['action' => 'maintain'])->assertSuccessful();
        $this->assertSame([[self::CONSOLE, LoginServiceClient::ACTIVE]], LoginServiceClient::query()->get()->map(fn (LoginServiceClient $c): array => [$c->client_id, $c->state])->all());
        $this->assertDatabaseCount('unlisted_client_requests', 1);
        $this->travel(400)->days();
        $this->artisan('ident:login-client', ['action' => 'maintain'])->assertSuccessful();
        $this->assertDatabaseCount('unlisted_client_requests', 0);
    }

    public function test_a_failing_counter_does_not_break_the_answer(): void
    {
        DB::statement('drop table unlisted_client_requests');
        $this->token('client-fremd')->assertJsonPath('forwardedStatusCode', 403);
    }
}
