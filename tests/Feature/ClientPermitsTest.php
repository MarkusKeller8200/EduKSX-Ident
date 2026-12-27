<?php

namespace Tests\Feature;

use App\Access\AccessConfigurations;
use App\Claims\TokenRefused;
use App\Instances\ClientBindings;
use App\Models\Account;
use App\Models\ClientPermit;
use App\Models\LoginServiceClient;
use App\Models\ModuleInstance;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** «Nur Anmeldung», Organisation des Tokens und Profilangaben (#170, KONZEPT-ANMELDUNG OA4, OA7, FA8, VK13). Nur erfundene Daten. */
final class ClientPermitsTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const ORDER = 'BET-2026-170';

    private const PROFILE = ['sub' => 'x', 'name' => 'Erika Muster', 'given_name' => 'Erika', 'family_name' => 'Muster', 'email' => 'erika@schule.example', 'email_verified' => true];

    protected function setUp(): void
    {
        $this->rolesSetUp();
        $this->moduleInstance('glossary-permits', 'ident:access.state', $this->schuleA, $this->schuleB);
    }

    /** @param  array<string, mixed>  $options */
    private function permit(string $action, string $kind = ClientPermit::LOGIN_ONLY, string $client = 'client-glossary', array $options = []): int
    {
        return $this->artisan('ident:client', ['action' => $action, 'client' => $client, 'kind' => $kind, '--order' => self::ORDER, '--operator' => 'op-1', ...$options])->run();
    }

    /**
     * @param  array<string, mixed>  $userinfo
     * @return array<string, mixed>|null null = kein Token
     */
    private function token(string $subject, array $userinfo = [], string $client = 'client-glossary'): ?array
    {
        $response = $this->claims(['function' => 'function/preuserinfo', 'user' => ['id' => $subject], 'application' => ['client_id' => $client],
            'userinfo' => ['sub' => $subject, ...$userinfo]])->assertOk();
        if ($response->json('forwardedStatusCode') !== null) {
            $response->assertExactJson(['forwardedStatusCode' => 403, 'forwardedErrorMessage' => TokenRefused::MESSAGE]);

            return null;
        }

        return self::appended($response);
    }

    private function reason(): ?string
    {
        $details = DB::table('security_events')->where('action', 'ident.token.refused')->orderByDesc('id')->value('details');

        return is_string($details) ? json_decode($details, true)['reason'] ?? null : null;
    }

    private function teacher(string $subject, Organization ...$schools): Account
    {
        $account = $this->person($subject, ...$schools);
        foreach ($schools as $school) {
            $this->grant($account, 'pedagogy.teacher', $this->person("{$subject}-{$school->id}", $school), null, $school);
        }

        return $account;
    }

    public function test_a_token_without_roles_only_for_login_only(): void
    {
        $this->person('920', $this->schuleA);
        $this->assertNull($this->token('920'));
        $this->assertSame('no_assignment', $this->reason());

        $this->assertSame(0, $this->permit('allow'));
        $claims = $this->token('920') ?? [];
        $this->assertSame([], $claims['eduksx_orgs'], 'nennt nie eine Schule');
        $this->assertArrayNotHasKey('eduksx_roles', $claims);
        $this->assertArrayNotHasKey('eduksx_platform', $claims);

        $this->assertSame(0, $this->permit('withdraw'));
        $this->assertNull($this->token('920'), 'danach gilt OA4 ohne Ausnahme');
        $this->assertSame(['ident.client_permit.allowed', 'ident.client_permit.withdrawn'],
            DB::table('security_events')->where('action', 'like', 'ident.client_permit%')->orderBy('id')->pluck('action')->all());
    }

    public function test_the_log_names_both_people_and_the_reason_for_removal(): void
    {
        [$first, $second] = [$this->person('952'), $this->person('953')];
        $this->assertSame(0, $this->permit('allow', ClientPermit::LINK_EMAIL, options: ['--by' => $first->id]));
        $this->assertSame(0, $this->permit('confirm', ClientPermit::LINK_EMAIL, options: ['--by' => $second->id, '--operator' => 'op-2']));
        $this->assertSame(1, $this->permit('withdraw', ClientPermit::LINK_EMAIL), 'ohne Grund');
        $this->assertSame(1, $this->permit('withdraw', ClientPermit::LINK_EMAIL, options: ['--reason' => 'Frau Muster wollte das']), 'kein freier Text');
        $this->assertSame(0, $this->permit('withdraw', ClientPermit::LINK_EMAIL, options: ['--reason' => 'feature_off']));

        $log = fn (string $action): array => json_decode((string) DB::table('security_events')->where('action', "ident.client_permit.{$action}")->orderByDesc('id')->value('details'), true);
        $this->assertSame([$first->id, 'op-1', $second->id, self::ORDER], [$log('allowed')['requested_by'], $log('allowed')['requested_operator'], $log('allowed')['by'], $log('allowed')['order']]);
        $this->assertSame('feature_off', $log('withdrawn')['reason']);
        $this->assertSame(1, $this->permit('confirm', ClientPermit::LINK_EMAIL, options: ['--by' => $second->id, '--operator' => 'op-2']), 'wieder setzen: neuer Antrag');
    }

    public function test_login_only_keeps_its_form_without_a_manifest(): void
    {
        $this->connectModule('codex')->forceFill(['oidc_client_id' => 'client-codex'])->save();
        $this->person('950', $this->schuleA);
        $this->assertArrayHasKey('eduksx_roles', $this->token('950', client: 'client-codex') ?? [], 'ohne Vermerk Version 1');

        $this->assertSame(0, $this->permit('allow', client: 'client-codex'));
        $claims = $this->token('950', client: 'client-codex') ?? [];
        $this->assertSame([], $claims['eduksx_orgs']);
        $this->assertArrayNotHasKey('eduksx_roles', $claims);
        $this->assertNull($this->token('951', client: 'client-codex'), 'kein Konto in Ident');
        $this->assertSame('unknown_account', $this->reason());
    }

    public function test_login_only_works_with_several_schools_or_none_but_not_without_an_account(): void
    {
        $this->permit('allow');
        $this->person('921', $this->schuleA, $this->schuleB);
        $this->person('922');
        $this->assertSame([], ($this->token('921') ?? [])['eduksx_orgs']);
        $this->assertSame([], ($this->token('922') ?? [])['eduksx_orgs']);
        $this->assertNull($this->token('923'), 'kein Konto in Ident');
        $this->assertSame('unknown_account', $this->reason());
    }

    public function test_pupils_and_guardians_never_receive_a_token_without_roles(): void
    {
        $this->permit('allow');
        $pupil = $this->person('924', $this->schuleA, $this->schuleB);
        $assignment = $this->grant($pupil, 'pupil.student', $this->person('925', $this->schuleB), null, $this->schuleB);
        $this->assertNull($this->token('924'));
        $this->assertSame('excluded_group', $this->reason());
        $assignment->forceFill(['state' => 'suspended'])->save();
        $this->assertNull($this->token('924'), 'auch gesperrt');
    }

    public function test_login_only_does_not_open_a_locked_account_or_choose_a_school(): void
    {
        $this->permit('allow');
        $both = $this->teacher('926', $this->schuleA, $this->schuleB);
        $this->assertNull($this->token('926'), 'zwei Schulen mit Zuweisung: nie raten');
        $single = $this->person('927', $this->schuleA);
        DB::table('account_locks')->insert([['account_id' => $single->id, 'cause' => 'locked', 'created_at' => now()], ['account_id' => $both->id, 'cause' => 'locked', 'created_at' => now()]]);
        $this->assertNull($this->token('927'));
        $this->assertSame('account_locked', $this->reason());
    }

    public function test_orgs_name_only_the_school_of_the_token(): void
    {
        $person = $this->person('928', $this->schuleA, $this->schuleB);
        $this->grant($person, 'pedagogy.teacher', $this->person('929', $this->schuleB), null, $this->schuleB);
        $this->assertSame([$this->schuleB->id], array_column(($this->token('928') ?? [])['eduksx_orgs'], 'id'));
    }

    public function test_only_known_applications_without_a_school_can_be_login_only(): void
    {
        $this->assertSame(1, $this->permit('allow', client: 'client-unbekannt'));
        $this->assertSame(1, $this->permit('allow', 'alles'));
        $this->artisan('ident:client', ['action' => 'allow', 'client' => 'client-glossary', 'kind' => 'login_only', '--operator' => 'op-1'])->assertFailed();   // ohne Auftrag

        $this->moduleInstance('schule-a', 'ident:access.state', $this->schuleA);
        $instance = ModuleInstance::query()->where('name', 'schule-a')->sole();
        $instance->forceFill(['oidc_client_id' => 'client-a'])->save();
        $this->assertSame(0, $this->permit('allow', client: 'client-a'));
        $bindings = app(ClientBindings::class);
        $bindings->approve($bindings->request($instance, $this->person('930'), self::ORDER, 'op-1'), $this->person('931'), self::ORDER, 'op-2');
        $this->assertSame(1, $this->permit('allow', ClientPermit::LINK_EMAIL, 'client-a', ['--by' => $this->person('942')->id]), 'feste Organisation: nur mit Zustimmung der Schule');
        $this->assertSame(0, ClientPermit::query()->count(), 'die feste Organisation hebt den Vermerk auf');
        $this->assertStringContainsString('"reason":"binding"', str_replace(' ', '', (string) DB::table('security_events')->where('action', 'ident.client_permit.withdrawn')->value('details')));
        $this->assertSame(1, $this->permit('allow', client: 'client-a'));
        $this->assertSame(0, $this->permit('allow', ClientPermit::LINK_EMAIL, 'client-a', ['--by' => $this->person('945')->id, '--school-consent' => true]));
        $this->assertSame(0, $this->permit('confirm', ClientPermit::LINK_EMAIL, 'client-a', ['--by' => $this->person('946')->id, '--operator' => 'op-2']));
        $this->assertTrue(ClientPermit::query()->sole()->school_consent);
        ClientPermit::query()->update(['state' => ClientPermit::REQUESTED, 'requested_by' => $this->person('947')->id, 'school_consent' => false]);
        $this->assertSame(1, $this->permit('confirm', ClientPermit::LINK_EMAIL, 'client-a', ['--by' => $this->person('948')->id, '--operator' => 'op-2']), 'inzwischen feste Organisation');
    }

    public function test_name_and_address_only_where_the_school_released_the_access_role(): void
    {
        $this->teacher('932', $this->schuleA);
        $this->teacher('933', $this->schuleB);
        $this->assertNotNull($this->token('932'));
        $this->assertNull($this->token('932', self::PROFILE));
        $this->assertSame('profile_not_released', $this->reason());
        $this->assertNull($this->token('932', ['email' => 'erika@schule.example', 'email_verified' => true]));

        $this->assertNull($this->token('932', ['urn:zitadel:iam:user:metadata' => ['edulog_techid' => 'eA']]));
        $this->assertNotNull($this->token('932', ['urn:zitadel:iam:org:project:roles' => ['x' => []]]));

        $this->releaseAccessRole();
        $this->assertNotNull($this->token('932', self::PROFILE));
        $this->assertNull($this->token('933', self::PROFILE), 'die andere Schule hat nichts freigegeben');
        $this->assertStringNotContainsString('Erika', (string) json_encode(DB::table('security_events')->get()));
    }

    public function test_the_operator_allows_only_the_address_for_linking(): void
    {
        $this->teacher('934', $this->schuleA);
        $email = ['email' => 'erika@schule.example', 'email_verified' => true];
        [$first, $second] = [$this->person('940', $this->schuleA), $this->person('941', $this->schuleA)];
        $confirm = fn (Account $by, string $operator): int => $this->permit('confirm', ClientPermit::LINK_EMAIL, options: ['--by' => $by->id, '--operator' => $operator]);
        $this->assertSame(1, $this->permit('allow', ClientPermit::LINK_EMAIL), 'ohne Konto');
        $this->assertSame(1, $confirm($second, 'op-2'), 'kein Antrag');
        $this->assertSame(0, $this->permit('allow', ClientPermit::LINK_EMAIL, options: ['--by' => $first->id]));
        $this->assertNull($this->token('934', $email), 'ein Antrag gibt nichts');
        $this->assertSame(1, $confirm($first, 'op-2'), 'gleiches Konto');
        $this->assertSame(1, $confirm($second, 'OP-1'), 'gleiches Kürzel');
        $this->assertSame(0, $confirm($second, 'op-2'));
        $this->assertNull(ClientPermit::query()->sole()->requested_by);
        $this->assertNotNull($this->token('934', $email));
        $this->assertNull($this->token('934', self::PROFILE), 'nur die Adresse');
    }

    public function test_old_requests_for_the_address_expire(): void
    {
        $this->permit('allow', ClientPermit::LINK_EMAIL, options: ['--by' => $this->person('943')->id]);
        $this->permit('allow');
        $this->travel(31)->days();
        $this->assertSame(1, $this->permit('confirm', ClientPermit::LINK_EMAIL, options: ['--by' => $this->person('944')->id, '--operator' => 'op-2']));
        $this->artisan('ident:instance', ['action' => 'prune-audit'])->run();
        $this->assertSame(['login_only'], ClientPermit::query()->pluck('kind')->all());
    }

    public function test_applications_of_the_login_service_are_not_affected(): void
    {
        $this->person('935', $this->schuleA);
        $this->assertNull($this->token('935', self::PROFILE, 'client-verwaltung'), 'ohne Eintrag kein Token (#174)');
        LoginServiceClient::query()->create(['client_id' => 'client-verwaltung', 'label' => 'Verwaltung', 'purpose' => 'Anmeldedienst verwalten',
            'state' => LoginServiceClient::ACTIVE, 'order_reference' => self::ORDER, 'operator' => 'op-1']);
        $this->assertSame([], $this->token('935', self::PROFILE, 'client-verwaltung'), 'Verwaltung des Anmeldedienstes: Token ohne Organisationen und Rollen');
    }

    private function releaseAccessRole(): void
    {
        $access = self::access();
        $access['roles']['member'] = [];
        $access['access_role'] = 'member';
        $access['function_roles']['pedagogy.teacher'][] = 'member';
        $this->approveAccess($access);
        $service = app(AccessConfigurations::class);
        [$by, $second] = [$this->person('936', $this->schuleA), $this->person('937', $this->schuleA)];
        $c = $service->draft($this->schuleA, $this->glossary, [], true, $by, self::ORDER, 'op-1', ['for' => ['pedagogy.teacher'], 'task' => 'Fachbegriffe im Unterricht', 'confirmed' => true]);
        $service->validate($c, self::ORDER, 'op-1');
        $service->submit($c, self::ORDER, 'op-1');
        $service->approve($c, $second, self::ORDER, 'op-2');
        $service->publish($c, self::ORDER, 'op-1');
    }
}
