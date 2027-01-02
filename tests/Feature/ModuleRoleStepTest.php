<?php

namespace Tests\Feature;

use App\Access\ModuleRoles;
use App\Access\ModuleRoleSteps;
use App\Access\ModuleRoleUpkeep;
use App\Models\Account;
use App\Models\LoginServiceClient;
use App\Models\ModuleAssignment;
use App\Models\ModuleRoleStep;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\FakeIdent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ModuleRoleFixtures;
use Tests\TestCase;

/** Schnittstelle und Bestätigungsseite für Rollen im Modul (#183; KONZEPT-ROLLEN §8m VM7, VM8). Nur erfundene Daten. */
final class ModuleRoleStepTest extends TestCase
{
    use ModuleRoleFixtures {
        ModuleRoleFixtures::setUp as private moduleRoleSetUp;
    }
    use RefreshDatabase;

    private const CLIENT = 'client-bestaetigung';

    private FakeIdent $provider;

    private string $token;

    private Account $free;

    protected function setUp(): void
    {
        $this->moduleRoleSetUp();
        $this->release();
        $this->free = $this->person('960', $this->schuleA);
        $this->token = $this->moduleInstance('module-roles-api', 'ident:access.module_roles', $this->schuleA);
        $this->provider = FakeIdent::install('ident', clientId: self::CLIENT);
        Account::query()->update(['issuer' => FakeIdent::ISSUER]);
        config(['ident.issuer' => FakeIdent::ISSUER, 'ident.module_roles.client_id' => self::CLIENT, 'app.url' => 'https://ident.example']);
        LoginServiceClient::query()->create(['client_id' => self::CLIENT, 'label' => 'Bestätigung', 'purpose' => 'Rollen im Modul bestätigen', 'state' => LoginServiceClient::ACTIVE,
            'order_reference' => self::ORDER, 'operator' => 'test-op']);
        $this->provider->subject = $this->granter->subject;
        $this->provider->amr = ['user', 'mfa'];
        $this->token($this->granter, 'preaccesstoken');   // Lieferung an die handelnde Person: Nachweis der Sitzung (VM22 k)
    }

    /** @param  array<string, mixed>  $body */
    private function api(string $path, array $body, ?string $token = null): TestResponse
    {
        return $this->postJson("/api/v1/access/module-roles/{$path}", $body, ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /** @param  array<string, mixed>  $override */
    private function begin(array $override = []): TestResponse
    {
        return $this->api('steps', [...['organization_id' => $this->schuleA->id, 'actor' => $this->granter->subject, 'subject' => $this->free->subject, 'role' => 'editor',
            'action' => 'assign', 'until' => now('Europe/Zurich')->addDays(20)->toDateString(), 'return_path' => '/verwaltung/rollen?seite=2'], ...$override]);
    }

    /** @return array{0: string, 1: string} Pfad der Seite und Cookie nach der Anmeldung */
    private function signIn(string $url): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $redirect = $this->get('https://ident.example'.$path)->assertStatus(303);
        $cookie = collect($redirect->headers->getCookies())->sole();
        $this->assertSame(['__Host-eduksx-rolle', true, true, 'lax', '/'], [$cookie->getName(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getPath()]);
        $callback = $this->provider->authorize((string) $redirect->headers->get('Location'));

        return [$callback, (string) $cookie->getValue()];
    }

    private function page(string $url, string $cookie): TestResponse
    {
        return $this->withUnencryptedCookie('__Host-eduksx-rolle', $cookie)->get($url);
    }

    /** @param  array<string, string>  $data */
    private function submit(string $url, string $cookie, array $data): TestResponse
    {
        return $this->withUnencryptedCookie('__Host-eduksx-rolle', $cookie)->post($url, $data);
    }

    private static function formToken(TestResponse $page): string
    {
        return preg_match('/name="token" value="([0-9a-f]{64})"/', (string) $page->getContent(), $m) === 1 ? $m[1] : '';
    }

    private function outcome(string $id): ?string
    {
        return $this->getJson("/api/v1/access/module-roles/steps/{$id}", ['Authorization' => "Bearer {$this->token}"])->assertOk()->json('outcome');
    }

    // --- Personen abfragen (VM8) ---

    public function test_people_answers_only_shortly_after_a_delivery_to_the_actor(): void
    {
        $body = ['organization_id' => $this->schuleA->id, 'actor' => '902', 'subjects' => ['903']];
        $this->api('people', $body)->assertOk();
        $this->travel(16)->minutes();
        $without = $this->api('people', $body)->assertForbidden();
        $noRight = $this->api('people', [...$body, 'actor' => '903'])->assertForbidden();
        $this->assertSame($noRight->json('detail'), $without->json('detail'));   // von aussen nicht zu unterscheiden
        $this->assertStringContainsString('no_session', DB::table(SecurityLog::table())->where('action', 'ident.module_role_access')->get()->toJson());
        app(ModuleRoleUpkeep::class)->maintain();
        $this->assertSame(0, DB::table('module_role_sessions')->count());

        $request = ['function' => 'function/preaccesstoken', 'user' => ['id' => '902'], 'application' => ['client_id' => 'client-glossary']];
        $this->claims([...$request, 'actor' => ['user_id' => '903']])->assertOk();   // jemand anderes handelt für die Person
        $this->claims([...$request, 'user' => ['id' => '903']])->assertOk();   // darf nicht vergeben: kein Eintrag
        $this->claims([...$request, 'function' => 'function/preuserinfo'])->assertOk();   // auch Userinfo und Introspection: kein Beleg
        $this->assertSame(0, DB::table('module_role_sessions')->count());
        $this->claims($request)->assertOk();
        $this->claims($request)->assertOk();
        $this->assertSame(1, DB::table('module_role_sessions')->count());
        $this->api('people', $body)->assertOk();

        DB::table('module_role_sessions')->delete();
        config(['ident.module_roles.enabled' => false]);
        $this->claims($request)->assertOk();
        $this->assertSame(0, DB::table('module_role_sessions')->count());
    }

    public function test_people_shows_only_roles_of_this_module(): void
    {
        $this->step('assign', $this->free, 'editor', 30);
        $this->step('suspend', $this->teacher, 'editor', 5);
        $data = $this->api('people', ['organization_id' => $this->schuleA->id, 'actor' => '902', 'subjects' => ['902', '903', '960', '999']])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertSame(['organization', 'people', 'assignable_roles', 'review_pending', 'limits'], array_keys($data));
        $this->assertSame([['role' => 'editor', 'second_person' => false], ['role' => 'lead', 'second_person' => true]], $data['assignable_roles']);
        [$self, $teacher, $free, $unknown] = $data['people'];
        $this->assertTrue($self['self']);
        $this->assertSame([], array_merge(...array_column($self['roles'], 'actions')));
        $this->assertSame([], $self['assignable']);
        $this->assertSame(['editor', 'reader'], array_column($teacher['roles'], 'role'));
        $this->assertSame(['suspended', 'active'], array_column($teacher['roles'], 'state'));
        $this->assertSame([['resume'], ['suspend']], array_column($teacher['roles'], 'actions'));
        $this->assertSame(['lead'], $teacher['assignable']);
        $this->assertSame(['module'], array_column($free['roles'][0]['sources'], 'origin'));
        $this->assertSame(['assign', 'revoke', 'suspend'], $free['roles'][0]['actions']);
        $this->assertSame(['id' => '999', 'self' => false, 'roles' => [], 'assignable' => []], $unknown);
        $json = (string) json_encode($data);
        foreach (['pedagogy', 'administration', 'task_paused', 'Erika', $this->granter->id] as $never) {
            $this->assertStringNotContainsString($never, $json);
        }
        $log = DB::table(SecurityLog::table())->where('action', 'ident.module_role_access')->get()->toJson();
        $this->assertStringNotContainsString($this->teacher->id, $log);
    }

    public function test_people_answers_alike_for_unknown_foreign_and_excluded_persons(): void
    {
        $this->person('970', $this->schuleB)->forceFill(['issuer' => FakeIdent::ISSUER])->save();
        $pupil = $this->person('971', $this->schuleA);
        $pupil->forceFill(['issuer' => FakeIdent::ISSUER])->save();
        $this->give($pupil, 'pupil.student', $this->admin);
        $people = $this->api('people', ['organization_id' => $this->schuleA->id, 'actor' => '902', 'subjects' => ['970', '971', '972']])->assertOk()->json('people');
        foreach ($people as $person) {
            $this->assertSame([[], []], [$person['roles'], $person['assignable']]);
        }
    }

    public function test_people_needs_right_school_scope_and_stays_within_limits(): void
    {
        $body = ['organization_id' => $this->schuleA->id, 'actor' => '902', 'subjects' => ['903']];
        $this->api('people', [...$body, 'actor' => '903'])->assertForbidden();
        $this->assertSame($this->teacher->id, json_decode((string) DB::table(SecurityLog::table())->where('action', 'ident.module_role_access')->latest('id')->value('details'), true)['claimed_actor'] ?? null);
        $this->api('people', [...$body, 'actor' => 'unbekannt'])->assertForbidden();
        $this->api('people', [...$body, 'organization_id' => $this->schuleB->id])->assertNotFound();
        $this->api('people', [...$body, 'subjects' => []])->assertUnprocessable();
        $this->api('people', [...$body, 'subjects' => array_map(strval(...), range(1, 101))])->assertUnprocessable();
        $this->api('people', $body, $this->stateToken)->assertForbidden();
        config(['ident.module_roles.people_per_day' => 100]);
        $this->api('people', [...$body, 'subjects' => array_map(strval(...), range(1, 96))])->assertOk();
        $this->api('people', [...$body, 'subjects' => ['1', '2', '903']])->assertOk();   // heute schon gezählt
        $this->api('people', [...$body, 'subjects' => ['neu-1', 'neu-2', 'neu-3']])->assertTooManyRequests();
        $this->api('people', $body)->assertOk();   // wer schon gezählt ist, bleibt abfragbar
        config(['ident.module_roles.enabled' => false]);
        $this->api('people', $body)->assertStatus(503);
    }

    // --- Anstossen (VM7) ---

    public function test_starting_changes_nothing_and_never_tells_whether_it_is_possible(): void
    {
        $ok = $this->begin()->assertCreated();
        $this->assertStringStartsWith('https://ident.example/rollen/', $ok->json('url'));
        foreach ([['subject' => 'unbekannt'], ['actor' => 'unbekannt'], ['subject' => '902'], ['role' => 'exporter']] as $override) {
            $this->assertSame(array_keys($ok->json()), array_keys($this->begin($override)->assertCreated()->json()));
        }
        $this->assertSame(0, ModuleAssignment::query()->count());
        $this->assertNull($this->outcome($ok->json('id')));
        $other = $this->moduleInstance('module-roles-other', 'ident:access.module_roles', $this->schuleA);
        $this->getJson('/api/v1/access/module-roles/steps/'.$ok->json('id'), ['Authorization' => "Bearer {$other}"])->assertNotFound();
        // Instanz einer anderen Schule: abgewiesen, obwohl die angefragte Schule die Vergabe freigegeben hat (#245)
        $foreign = $this->moduleInstance('module-roles-b', 'ident:access.module_roles', $this->schuleB);
        $people = ['organization_id' => $this->schuleA->id, 'actor' => '902', 'subjects' => ['903']];
        $this->api('people', $people)->assertOk();
        $this->api('people', $people, $foreign)->assertNotFound();
        $this->api('steps', ['organization_id' => $this->schuleA->id, 'actor' => '902', 'subject' => $this->free->subject, 'role' => 'editor', 'action' => 'assign',
            'until' => now('Europe/Zurich')->addDays(20)->toDateString(), 'return_path' => '/'], $foreign)->assertNotFound();
        $this->getJson('/api/v1/access/module-roles/steps/'.$ok->json('id'), ['Authorization' => "Bearer {$foreign}"])->assertNotFound();
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function invalidSteps(): array
    {
        return [
            'andere Adresse' => [['return_path' => 'https://boese.example']], 'zwei Schrägstriche' => [['return_path' => '//boese.example']],
            'Rückstrich' => [['return_path' => '/\\boese.example']], 'Zeilenumbruch' => [['return_path' => "/a\nb"]], 'ohne Pfad' => [['return_path' => null]],
            'freier Grund' => [['action' => 'suspend', 'reason' => 'krank']], 'Grund beim Vergeben' => [['reason' => 'task_paused']],
            'ohne Ende' => [['until' => null]], 'Ende beim Entziehen' => [['action' => 'revoke']], 'unbekannter Schritt' => [['action' => 'loeschen']], 'fremdes Feld' => [['note' => 'x']],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('invalidSteps')]
    public function test_invalid_step_is_refused(array $override): void
    {
        $this->begin($override)->assertUnprocessable();
        $this->assertSame(0, ModuleRoleStep::query()->count());
    }

    public function test_without_registered_application_nothing_starts(): void
    {
        LoginServiceClient::query()->delete();
        $this->begin()->assertStatus(503);
    }

    // --- Bestätigen ---

    public function test_confirming_with_passkey_applies_the_step_once(): void
    {
        $id = $this->begin()->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $this->assertSame(['login', '0', 'openid'], [$this->provider->authorizations[0]['prompt'], $this->provider->authorizations[0]['max_age'], $this->provider->authorizations[0]['scope']]);
        $this->page($callback, $cookie)->assertRedirect("https://ident.example/rollen/{$id}");
        Http::assertSent(fn (ClientRequest $r): bool => str_ends_with($r->url(), '/token') && ! $r->hasHeader('Authorization') && is_string($r['code_verifier'])
            && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $this->provider->authorizations[0]['code_challenge']);
        $page = $this->page("https://ident.example/rollen/{$id}", $cookie)->assertOk()->assertSee('Rolle geben')->assertSee('Schule Rollen A')->assertSee('Erika Muster')
            ->assertSee('Begriffe bearbeiten')->assertDontSee('Das ist ein Antrag')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertStringContainsString('frame-ancestors', (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame(0, ModuleAssignment::query()->count(), 'Ansehen ändert nichts');

        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['token' => self::formToken($page), 'decision' => 'confirm'])
            ->assertRedirect("https://glossary.example/verwaltung/rollen?seite=2&ident_step={$id}");
        $this->assertSame('assigned', $this->outcome($id));
        $this->assertSame($this->granter->id, $this->assignment($this->free)->granted_by);
        $this->assertStringContainsString($id, DB::table(SecurityLog::table())->where('action', 'ident.module_role.assigned')->get()->toJson());

        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['token' => self::formToken($page), 'decision' => 'confirm'])->assertOk()->assertSee('Erledigt');
        $this->page($callback, $cookie)->assertNotFound();
        $this->assertSame(1, DB::table('module_role_acts')->count());
    }

    public function test_request_and_cancel(): void
    {
        $id = $this->begin(['role' => 'lead'])->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $this->page($callback, $cookie);
        $page = $this->page("https://ident.example/rollen/{$id}", $cookie)->assertSee('Das ist ein Antrag');
        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['token' => self::formToken($page), 'decision' => 'cancel'])->assertRedirect();
        $this->assertSame('cancelled', $this->outcome($id));
        $this->assertSame(0, ModuleAssignment::query()->count());
    }

    /** @return array<string, array{0: list<string>|null, 1: string, 2: string}> */
    public static function weakLogins(): array
    {
        return [
            'Passwort und Code' => [['pwd', 'otp', 'mfa'], '902', 'mit Ihrem Passkey'],
            'nur Passwort' => [['pwd'], '902', 'mit Ihrem Passkey'],
            'anderes Konto' => [['user', 'mfa'], '900', 'anderen Konto'],
            'unbekanntes Konto' => [['user', 'mfa'], 'fremd', 'anderen Konto'],
        ];
    }

    /** @param  list<string>  $amr */
    #[DataProvider('weakLogins')]
    public function test_other_proof_or_person_confirms_nothing(array $amr, string $subject, string $message): void
    {
        [$this->provider->amr, $this->provider->subject] = [$amr, $subject];
        $id = $this->begin()->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $this->page($callback, $cookie)->assertForbidden()->assertSee($message);
        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['decision' => 'confirm', 'token' => hash_hmac('sha256', "module-role|form|{$id}", $cookie)])->assertForbidden();
        $this->assertSame(0, ModuleAssignment::query()->count());
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'ident.module_role_refused')->count());
    }

    public function test_old_login_does_not_count(): void
    {
        $this->provider->freshLogin = false;
        $this->provider->authTime = now()->subMinutes(5)->getTimestamp();
        $id = $this->begin()->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $this->page($callback, $cookie)->assertForbidden();
    }

    public function test_step_is_bound_to_browser_form_and_time(): void
    {
        $id = $this->begin()->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $foreign = str_repeat('a', 43);
        $this->page($callback, $foreign)->assertNotFound();
        $this->page($callback, $cookie)->assertRedirect();
        $page = $this->page("https://ident.example/rollen/{$id}", $cookie);
        $this->submit("https://ident.example/rollen/{$id}", $foreign, ['token' => self::formToken($page), 'decision' => 'confirm'])->assertForbidden();
        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['token' => str_repeat('0', 64), 'decision' => 'confirm'])->assertForbidden();
        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['decision' => 'confirm'])->assertForbidden();
        $this->travel(ModuleRoleSteps::TTL_MINUTES)->minutes();
        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['token' => self::formToken($page), 'decision' => 'confirm'])->assertStatus(409)->assertSee('Zeit ist abgelaufen');
        $this->assertSame('cancelled', $this->outcome($id));
        $this->assertSame(0, ModuleAssignment::query()->count());
        $this->travel(1)->days();
        app(ModuleRoleUpkeep::class)->maintain();
        $this->assertSame(0, ModuleRoleStep::query()->count());
    }

    public function test_rules_apply_again_when_confirming(): void
    {
        $id = $this->begin()->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $this->page($callback, $cookie);
        $page = $this->page("https://ident.example/rollen/{$id}", $cookie);
        DB::table('role_assignments')->where('account_id', $this->granter->id)->update(['state' => 'revoked']);
        $this->submit("https://ident.example/rollen/{$id}", $cookie, ['token' => self::formToken($page), 'decision' => 'confirm'])->assertRedirect();
        $this->assertSame('not_possible', $this->outcome($id));
        $this->assertSame(0, ModuleAssignment::query()->count());
    }

    public function test_impossible_step_ends_on_the_page_without_reason(): void
    {
        $id = $this->begin(['subject' => 'unbekannt'])->json('id');
        [$callback, $cookie] = $this->signIn("/rollen/{$id}");
        $this->page($callback, $cookie)->assertRedirect();
        $this->page("https://ident.example/rollen/{$id}", $cookie)->assertStatus(409)->assertSee('im Modul nicht möglich')->assertDontSee('unbekannt');
        $this->assertSame('not_possible', $this->outcome($id));
    }

    /** Beim Entziehen sagt die Seite, dass die Rolle aus der Funktion bleibt. */
    public function test_revoking_tells_when_the_role_stays_through_the_function(): void
    {
        foreach ([$this->teacher, $this->free] as $person) {
            app(ModuleRoles::class)->perform('assign', $this->glossary, $this->schuleA, $this->granter, $person, 'editor', now('Europe/Zurich')->addDays(20)->toDateString());
            [$callback, $cookie] = $this->signIn((string) $this->begin(['subject' => $person->subject, 'action' => 'revoke', 'until' => null])->json('url'));
            $page = $this->page((string) $this->page($callback, $cookie)->headers->get('Location'), $cookie)->assertOk();
            $person === $this->teacher ? $page->assertSee('auch aus ihrer Funktion') : $page->assertDontSee('auch aus ihrer Funktion');
        }
        // gesperrte Funktion: Die Seite sagt nichts dazu
        DB::table('role_assignments')->where('account_id', $this->teacher->id)->update(['state' => 'suspended']);
        [$callback, $cookie] = $this->signIn((string) $this->begin(['subject' => $this->teacher->subject, 'action' => 'revoke', 'until' => null])->json('url'));
        $this->page((string) $this->page($callback, $cookie)->headers->get('Location'), $cookie)->assertOk()->assertDontSee('auch aus ihrer Funktion');
    }
}
