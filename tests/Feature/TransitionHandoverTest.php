<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\ModulePeople;
use App\Access\RoleAssignments;
use App\Access\TransitionClaims;
use App\Access\TransitionTransfers;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Mail\PortalMessageMail;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\RoleAssignment;
use App\Models\Transition;
use App\Models\TransitionClaim;
use App\Models\TransitionTransfer;
use App\Portal\PortalDates;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/**
 * Bestätigte Zuweisungen im Übertritt (#37; KONZEPT-IDENT §3d UT5, UT6, UT14, UT16, IA13). Schule A nimmt auf, Schule B
 * gibt ab. Nur erfundene Daten.
 */
final class TransitionHandoverTest extends TestCase
{
    use PortalFixtures, RefreshDatabase {
        PortalFixtures::setUp as private fixtures;
    }

    private const T = '7b0c1f2e-0000-4000-8000-000000000001';

    private const GEMEINDE = '7b0c1f2e-0000-4000-8000-0000000000a1';

    private const KLASSE = '7b0c1f2e-0000-4000-8000-0000000000c1';

    private const FALL = '7b0c1f2e-0000-4000-8000-0000000000d1';

    private const CODE_ID = '7b0c1f2e-0000-4000-8000-0000000000e1';

    private const CODE = 'Q2hyaXN0bWFzLWdlaGVpbWVyLWNvZGUtbWl0LTMyLWJ5dGVz';

    private const URL = '/api/v1/transitions/'.self::T;

    private const PAGE = '/portal/uebertritt/bestaetigen';

    private ConnectedModule $registry;

    private string $token;

    private Account $lena;

    private Account $gina;

    protected function setUp(): void
    {
        $this->fixtures();
        $this->travelTo(Carbon::parse('2027-02-01T10:00:00Z'));
        config(['ident.transitions.enabled' => true, 'app.url' => 'https://ident.example']);
        $this->registry = $this->connectModule('registry', ['sender'], ['ident.access.changed']);
        $this->manifest();
        $this->token = $this->issue('registry-a');
        $this->installation()->forceFill(['return_url' => 'https://registry.example/uebertritt/zurueck'])->save();
        Transition::query()->create(['id' => self::T, 'organization_id' => $this->schuleA->id, 'school_year' => 2027, 'state' => 'open',
            'sequence' => 1, 'sending_organizations' => [self::GEMEINDE], 'classes' => [self::KLASSE], 'single_cases' => [self::FALL]]);
        $this->lena = $this->staff('lena', 'Lena Lehrperson', $this->schuleA);
        $this->gina = $this->staff('gina', 'Gina Gast', $this->schuleB);
    }

    /** @param  array<string, mixed>  $ability */
    private function manifest(array $ability = []): void
    {
        $this->registry->forceFill(['manifest' => [...$this->registry->manifest, 'access' => [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['pupils.read' => self::ability(['scope_types' => ['organization', 'transition', 'transition_class', 'transition_case'], 'label' => 'Klasse im Übertritt lesen', ...$ability]),
                'proposals.create' => self::ability(['scope_types' => ['transition', 'sending_organization'], 'label' => 'Personen vorschlagen'])],
            'roles' => ['sender' => ['pupils.read'], 'lead' => ['proposals.create']],
            'function_roles' => ['transition.teacher' => ['sender'], 'transition.administration_head' => ['lead'], 'pedagogy.teacher' => ['sender']],
        ]]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($this->registry));
        foreach ($register->pending($this->registry) as $pending) {
            $this->assertTrue($register->approve($this->registry, (string) $pending->fingerprint, 'test-op'));
        }
    }

    private function issue(string $name, string $scope = 'ident:transitions.assign', ?string $organization = null): string
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => 'registry', '--operator' => 'test-op',
            '--scope' => [$scope], '--organization' => [$organization ?? $this->schuleA->name]])->assertSuccessful();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), $this->installation($name), 'test')['plain'];
    }

    private function installation(string $name = 'registry-a'): ModuleInstance
    {
        return ModuleInstance::query()->where('name', $name)->sole();
    }

    /** @param  array<string, mixed>|null  $body */
    private function api(string $method, string $path, ?array $body = null, ?string $token = null): TestResponse
    {
        return $this->json($method, self::URL.$path, $body ?? [], ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /** @return array<string, mixed> */
    private function claimBody(string $id = self::CODE_ID, string $code = self::CODE, string $expires = '2027-02-10T10:00:00Z'): array
    {
        return ['organization_id' => (string) $this->schuleA->id, 'claims' => [['claim_id' => $id, 'claim_hash' => hash('sha256', $code), 'expires_at' => $expires]]];
    }

    /**
     * @param  array<string, mixed>  $override  null entfernt das Feld
     * @return array<string, mixed>
     */
    private function entry(array $override = []): array
    {
        return array_filter([...['sub' => 'lena', 'function_role' => 'transition.teacher', 'scope' => ['transition_class' => self::KLASSE],
            'sending_organization' => self::GEMEINDE, 'valid_until' => '2027-07-31'], ...$override], fn (mixed $v): bool => $v !== null);
    }

    /** @param  array<string, mixed>  $override */
    private function byCode(array $override = []): array
    {
        return $this->entry(['sub' => null, 'claim_id' => self::CODE_ID, ...$override]);
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function handOver(array $entries, string $nonce = 'einmalwert-nummer-1'): TestResponse
    {
        return $this->api('POST', '/assignments', ['organization_id' => (string) $this->schuleA->id, 'nonce' => $nonce, 'assignments' => $entries]);
    }

    private function redeemed(?Account $by = null): TransitionClaim
    {
        $this->api('POST', '/claims', $this->claimBody())->assertOk();
        $claim = app(TransitionClaims::class)->redeem($by ?? $this->gina, self::CODE);
        $this->assertNotNull($claim);

        return $claim;
    }

    /** Übergeben, als Anna anmelden und die Seite öffnen. */
    private function openPage(array $entries, string $nonce = 'einmalwert-nummer-1'): string
    {
        $url = (string) $this->handOver($entries, $nonce)->assertStatus(202)->json('confirmation_url');
        $this->ident->authTime = null;   // jetzt frisch bestätigt
        $this->signIn($this->anna);
        $this->get(substr($url, strlen('https://ident.example')))->assertRedirect(self::PAGE);

        return (string) $this->transferId();
    }

    private function transferId(): ?string
    {
        return TransitionTransfer::query()->value('id');
    }

    /** @param  list<int>  $selected */
    private function confirm(string $transfer, array $selected = [0], ?string $shown = null): TestResponse
    {
        return $this->from(self::PAGE)->post(self::PAGE, ['transfer' => $transfer, 'entries' => $selected, 'shown' => $shown ?? $this->sealed() ?? 'nichts']);
    }

    /** Was die Seite gezeigt hat, wie sie es zurückschickt. */
    private function sealed(): ?string
    {
        return $this->get(self::PAGE)->viewData('page')['props']['shown'] ?? null;
    }

    private function assertMatches(string $schema, TestResponse $response): void
    {
        $api = json_decode((string) file_get_contents(base_path('openapi/ident-v1.json')));
        $result = (new Validator)->validate(json_decode((string) $response->getContent()), $api->components->schemas->{$schema});
        $this->assertTrue($result->isValid(), $schema.': '.json_encode($result->error()?->keyword()).' '.$response->getContent());
    }

    public function test_the_school_confirms_and_the_registry_reads_what_came_out(): void
    {
        $answer = $this->handOver([$this->entry(), $this->entry(['sub' => 'unbekannt'])])->assertStatus(202)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertMatches('TransitionAssignments', $answer);
        $this->assertSame(0, RoleAssignment::query()->where('function_role', 'transition.teacher')->count(), 'Das Token allein genügt nie');

        // nicht angemeldet: Die Kennung bleibt über die Anmeldung hinweg in der Sitzung, danach geht es direkt weiter
        $this->get(substr((string) $answer->json('confirmation_url'), strlen('https://ident.example')))->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertRedirect(route('portal.login'));
        $this->login('anna')->assertRedirect(self::PAGE);
        $mark = TransitionTransfers::mark(self::T, self::KLASSE);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('state', 'ready')->where('receiving', $this->schuleA->name)->where('transition', self::T)
            ->where('entries.0.name', 'Lena Lehrperson')->where('entries.0.possible', true)->where('entries.0.bound', false)->where('entries.0.coded', false)->where('entries.0.mark', $mark)->where('entries.0.until', '2027-07-31')
            ->where('entries.1.name', null)->where('entries.1.possible', false)->missing('entries.0.assignment'));
        $this->assertSame(0, RoleAssignment::query()->where('function_role', 'transition.teacher')->count(), 'Die Vorschau hinterlässt nichts');
        $this->assertFalse($this->audited('ident.portal.assignment.granted'));

        $transfer = (string) $this->transferId();
        $this->confirm($transfer, [0, 1])->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('state', 'done')
            ->where('back', "https://registry.example/uebertritt/zurueck?transfer_id={$transfer}")->where('entries.0.possible', true)->where('entries.1.possible', false));
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        $this->assertSame([$this->lena->id, RoleAssignment::ACTIVE, $this->anna->id, "registry/{$transfer}"], [$assignment->account_id, $assignment->state, $assignment->requested_by, $assignment->basis]);
        $this->assertEquals(['transition' => self::T, 'transition_class' => self::KLASSE], $assignment->scopes);
        $this->assertTrue($this->audited('ident.portal.assignment.granted'));
        $this->assertTrue($this->audited('ident.portal.transition.confirmed'));
        $this->assertNull($this->transferId());
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('state', 'expired')->missing('receiving'));

        $list = $this->api('GET', '/assignments')->assertOk();
        $this->assertMatches('TransitionAssignmentList', $list);
        $this->assertSame([['assignment_id' => strtolower($assignment->id), 'sub' => 'lena', 'function_role' => 'transition.teacher', 'scope' => ['transition_class' => self::KLASSE], 'valid_until' => '2027-07-31']], $list->json('assignments'));
    }

    public function test_a_single_case_counts_only_for_its_child_and_only_the_school_and_the_person_see_it(): void
    {
        $transfer = $this->openPage([$this->entry(['scope' => ['transition_case' => self::FALL]])]);
        $page = $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.possible', true)->where('entries.0.single', true));
        $this->assertStringNotContainsString(self::FALL, (string) $page->getContent());
        $this->confirm($transfer)->assertOk();
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        $this->assertEquals(['transition' => self::T, 'transition_case' => self::FALL], $assignment->scopes, 'nie eine Klasse');
        $this->assertSame([['transition_case' => self::FALL]], array_column($this->api('GET', '/assignments')->assertOk()->json('assignments'), 'scope'));
        $this->assertSame(0, DB::table('security_events')->where('details', 'like', '%'.self::FALL.'%')->count());

        // Rechteverwaltung: sieht die Zuweisung, nie die Kennung
        $membership = DB::table('memberships')->where('account_id', $this->lena->id)->value('id');
        $url = "/portal/schule/personen/{$membership}";
        $this->signIn($this->anna);
        $shown = $this->get($url)->assertOk()->inertiaProps('assignments');
        $this->assertStringContainsString('Einzelner Schulwechsel', $shown[0]['scope']);
        $this->assertStringNotContainsString(self::FALL, (string) json_encode($shown));
        $this->assertContains('transition.teacher', array_column($this->get('/portal/schule/personen')->inertiaProps('roleOptions'), 'value'));

        // Revision und Datenverantwortung erfahren nicht einmal, dass es sie gibt
        foreach (['governance.auditor', 'governance.data_owner'] as $i => $role) {
            $reader = $this->staff("leser{$i}", "Lara Leser {$i}", $this->schuleA);
            $this->install($reader, $role);
            $this->signIn($reader);
            $this->assertSame([], $this->get($url)->assertOk()->inertiaProps('assignments'));
            $this->assertNotContains('transition.teacher', array_column($this->get('/portal/schule/personen')->inertiaProps('roleOptions'), 'value'));
            if ($role === 'governance.auditor') {
                // auch das Protokoll nennt dazu weder Person noch Rolle
                $this->readAudit();
                $entries = collect($this->get('/portal/schule/protokoll')->assertOk()->inertiaProps('entries'));
                $this->assertStringNotContainsString('transition.teacher', (string) $entries->toJson());
                $this->assertStringNotContainsString('transition_case', (string) $entries->toJson());
            }
        }
        // die Rolle endet mit dem Kind: Die Verwaltung eines Moduls sieht die Person deswegen nie
        $people = app(ModulePeople::class);
        $scope = $people->scope(ConnectedModule::query()->where('module_key', 'registry')->sole(), $this->schuleA);
        $this->assertSame([], $people->load($scope, [$this->lena->id])[$this->lena->id]->fromFunctions ?? []);
        $this->flushSession();
        $this->login('lena');
        $this->assertCount(1, $this->get('/portal')->inertiaProps('memberships.0.roles'));

        $this->artisan('ident:assign', ['action' => 'list', '--org' => $this->schuleA->id, '--operator' => 'test-op'])->doesntExpectOutputToContain(self::FALL)->expectsOutputToContain('(verborgen)')->assertSuccessful();

        // fällt der Schulwechsel weg, endet die Rolle sofort; die Klasse bleibt unberührt
        $transfer = $this->openPage([$this->entry()], 'einmalwert-nummer-2');
        $this->confirm($transfer)->assertOk();
        $report = $this->issue('registry-report', 'ident:transitions.report');
        $this->api('PUT', '', ['transition_id' => self::T, 'organization_id' => (string) $this->schuleA->id, 'school_year' => 2027, 'state' => 'open', 'sequence' => 2,
            'sending_organizations' => [self::GEMEINDE], 'classes' => [self::KLASSE], 'single_cases' => []], $report)->assertOk();
        $this->assertSame(RoleAssignment::REVOKED, $assignment->refresh()->state);
        $this->assertSame([['transition_class' => self::KLASSE]], array_column($this->api('GET', '/assignments')->json('assignments'), 'scope'));
    }

    public function test_a_single_case_never_comes_from_a_written_order(): void
    {
        $this->artisan('ident:assign', ['action' => 'request', '--org' => $this->schuleA->id, '--account' => $this->lena->id, '--role' => 'transition.teacher', '--until' => '2027-07-30T00:00:00Z',
            '--scope' => ['transition:'.self::T, 'transition_case:'.self::FALL], '--requested-by' => $this->anna->id, '--order' => 'SCH-2027-1', '--operator' => 'test-op'])
            ->doesntExpectOutputToContain(self::FALL)->assertFailed();
        $this->assertSame(0, RoleAssignment::query()->where('function_role', 'transition.teacher')->count());
    }

    public function test_a_person_redeems_and_the_school_confirms(): void
    {
        $answer = $this->api('POST', '/claims', $this->claimBody())->assertOk();
        $this->assertMatches('TransitionClaims', $answer);
        $this->assertSame(['https://ident.example/portal/uebertritt/einloesen', 'open'], [$answer->json('redeem_url'), $answer->json('claims.0.state')]);

        // Einlöseseite: ohne Anmeldung kein Einlösen, danach zurück auf dieselbe Seite
        $this->page('/portal/uebertritt/einloesen', 'transition/redeem', fn (AssertableInertia $p) => $p->where('named', false));
        $this->post('/portal/uebertritt/einloesen', ['code' => self::CODE])->assertRedirect(route('portal.login'));
        $this->ident->subject = 'gina';
        $this->ident->amr = ['pwd'];
        $start = $this->get('/portal/anmelden/start?ziel=einloesen')->assertRedirect();
        $this->get($this->ident->authorize((string) $start->headers->get('Location')))->assertRedirect(route('portal.transition.redeem'));
        $this->post('/portal/uebertritt/einloesen', ['code' => self::CODE])->assertRedirect(route('portal.home'))->assertSessionHas('success');
        $this->post('/portal/uebertritt/einloesen', ['code' => self::CODE])->assertRedirect(route('portal.transition.redeem'))->assertSessionHas('error');
        $mark = TransitionTransfers::mark(self::T, self::CODE_ID);
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->has('transitions', 0)->where('claims.0.organization', $this->schuleA->name)->where('claims.0.mark', $mark));
        $this->assertSame([['claim_id' => self::CODE_ID, 'state' => 'redeemed']], $this->api('GET', '/claims')->assertOk()->json('claims'));

        $transfer = $this->openPage([$this->byCode(['anchor_organization_id' => (string) $this->schuleB->id])]);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.name', 'Gina Gast')->where('entries.0.bound', true)->where('entries.0.mark', $mark));
        $this->assertSame(TransitionClaim::REDEEMED, TransitionClaim::query()->sole()->state, 'Ansehen verbraucht nichts');
        $this->confirm($transfer)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', true));
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        $this->assertSame([$this->gina->id, $this->schuleB->id], [$assignment->account_id, $assignment->sending_organization_id]);

        // verbraucht: nur die Kennung bleibt, und sie lässt sich nicht nochmals hinterlegen
        $claim = TransitionClaim::query()->sole();
        $this->assertSame([TransitionClaim::SPENT, null, null, null], [$claim->state, $claim->claim_hash, $claim->account_id, $claim->expires_at]);
        $this->api('POST', '/claims', $this->claimBody())->assertStatus(409);
        $this->assertSame([], $this->api('GET', '/claims')->json('claims'));
        $list = $this->api('GET', '/assignments');
        $this->assertMatches('TransitionAssignmentList', $list);
        $this->assertSame(self::CODE_ID, $list->json('assignments.0.claim_id'));
        $this->assertArrayNotHasKey('sub', $list->json('assignments.0'));
    }

    public function test_only_a_fresh_passkey_and_the_right_confirm(): void
    {
        $entries = [$this->entry()];
        $transfer = $this->openPage($entries);
        $this->travel(11)->minutes();
        TransitionTransfer::query()->update(['expires_at' => now()->addMinutes(5)]);
        $this->confirm($transfer)->assertRedirect(self::PAGE)->assertSessionHas('error');
        $this->assertTrue($this->audited('ident.portal.refused', 'denied'));
        $this->assertSame($transfer, $this->transferId());

        // ohne Passkey: nichts über den Inhalt
        $path = self::PAGE."?transfer={$transfer}";
        $this->flushSession();
        $this->login('anna', false);
        $this->get($path);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('state', 'passkey')->missing('entries')->missing('receiving'));
        $this->confirm($transfer)->assertRedirect(self::PAGE);
        // ohne Recht, auch als Person der Schule
        foreach (['lena', 'gina'] as $subject) {
            $this->flushSession();
            $this->login($subject);
            $this->get($path);
            $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('state', 'forbidden')->missing('entries')->missing('receiving'));
            $this->confirm($transfer)->assertRedirect(self::PAGE);
        }
        // Sitzung für eine andere Schule (VS6)
        $this->schuleB->update(['portal_enabled_at' => now()]);
        $both = $this->staff('beide', 'Bea Beide', $this->schuleA, $this->schuleB);
        $this->install($both);
        $this->install($both, 'org_admin', $this->schuleB);
        $this->signIn($both, $this->schuleB);
        $this->get($path);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('state', 'other_school')->missing('entries'));
        $this->confirm($transfer)->assertRedirect(self::PAGE);
        $this->assertSame(0, RoleAssignment::query()->where('function_role', 'transition.teacher')->count());
        $this->assertSame($transfer, $this->transferId());
    }

    /** @return array<string, array{array<string, mixed>, 1?: ?string}> */
    public static function refusedEntries(): array
    {
        return [
            'eigenes Konto' => [['sub' => 'anna']],
            'ohne Zugehörigkeit' => [['sub' => 'gina']],
            'fremde Klasse' => [['scope' => ['transition_class' => self::CODE_ID]]],
            'fremde Schulgemeinde' => [['sending_organization' => self::CODE_ID]],
            'nicht gemeldeter Schulwechsel' => [['scope' => ['transition_case' => self::KLASSE]]],
            'Schulwechsel als Klasse' => [['scope' => ['transition_class' => self::FALL]]],
            'Leitung mit einzelnem Schulwechsel' => [['function_role' => 'transition.administration_head', 'scope' => ['transition_case' => self::FALL]]],
            'zu spätes Ende' => [['valid_until' => '2027-08-01']],
            'vergangenes Ende' => [['valid_until' => '2027-01-31']],
            'keine Rolle des Übertritts' => [['function_role' => 'pedagogy.teacher']],
            'Rolle ohne Modulrolle' => [['function_role' => 'transition.special_needs']],
            'Leitung mit Klasse' => [['function_role' => 'transition.administration_head']],
            'unbekannte abgebende Schule' => [['anchor_organization_id' => self::CODE_ID]],
            'ohne Namen' => [[], 'UPDATE accounts SET display_name = NULL WHERE subject = \'lena\''],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('refusedEntries')]
    public function test_an_entry_that_fails_a_check_creates_nothing_and_the_others_stand(array $override, ?string $sql = null): void
    {
        $carl = $this->staff('carl', 'Carl Kollege', $this->schuleA);
        if ($sql !== null) {
            DB::statement($sql);
        }
        $transfer = $this->openPage([$this->entry($override), $this->entry(['sub' => 'carl'])]);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.name', null)->where('entries.0.possible', false)->where('entries.1.possible', true));
        $this->confirm($transfer, [0, 1])->assertOk();
        $this->assertSame([$carl->id], RoleAssignment::query()->whereNotNull('transition_sending_id')->pluck('account_id')->all());
    }

    public function test_locked_accounts_pupils_and_sensitive_rights_are_refused(): void
    {
        DB::table('account_locks')->insert(['account_id' => $this->lena->id, 'cause' => 'locked', 'created_at' => now()]);
        $carl = $this->staff('carl', 'Carl Kollege', $this->schuleA);
        $this->install($carl, 'pupil');
        $dora = $this->staff('dora', 'Dora Kollegin', $this->schuleA);
        $transfer = $this->openPage([$this->entry(), $this->entry(['sub' => 'carl']), $this->entry(['sub' => 'dora'])]);
        $this->confirm($transfer, [0, 1, 2])->assertOk();
        $this->assertSame([$dora->id], RoleAssignment::query()->whereNotNull('transition_sending_id')->pluck('account_id')->all());

        $this->travel(1)->seconds();   // die neue Fassung ist jünger
        $this->manifest(['approval' => true]);
        $transfer = $this->openPage([$this->entry(['sub' => 'beat'])], 'einmalwert-nummer-2');
        $this->confirm($transfer)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', false));
        $this->assertSame(0, RoleAssignment::query()->where('state', RoleAssignment::REQUESTED)->count(), 'auch kein Antrag');
    }

    public function test_the_lead_needs_a_code_and_the_whole_sending_municipality(): void
    {
        $lead = ['function_role' => TransitionTransfers::LEAD, 'scope' => ['sending_organization' => self::GEMEINDE]];
        $this->handOver([$this->entry($lead)])->assertStatus(422);   // nie mit Subjekt
        $this->redeemed();
        $transfer = $this->openPage([$this->byCode($lead)]);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.lead', true)->where('entries.0.bound', false)->where('entries.0.possible', true));
        // höchstens drei gültige Leitungen je Schulgemeinde
        for ($i = 1; $i <= TransitionTransfers::LEADS; $i++) {
            $assignment = $this->install($this->staff("leitung{$i}", "Leitung {$i}", $this->schuleB), TransitionTransfers::LEAD);
            $assignment->forceFill(['scopes' => ['transition' => self::T, 'sending_organization' => self::GEMEINDE], 'valid_until' => '2027-07-31 22:00:00'])->save();
        }
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.possible', false));
        $assignment->forceFill(['state' => RoleAssignment::REVOKED])->save();
        $this->confirm($transfer)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', true));

        // fällt die Schulgemeinde aus der Meldung weg, endet die Rolle
        $report = $this->issue('registry-m', 'ident:transitions.report');
        $this->api('PUT', '', ['transition_id' => self::T, 'organization_id' => (string) $this->schuleA->id, 'school_year' => 2027, 'state' => 'open', 'sequence' => 2,
            'sending_organizations' => [], 'classes' => [self::KLASSE], 'single_cases' => []], $report)->assertOk();
        $this->assertSame([], $this->api('GET', '/assignments')->json('assignments'));
    }

    public function test_the_person_can_withdraw_and_a_deleted_code_ends_the_transfer(): void
    {
        $claim = $this->redeemed();
        $transfer = $this->openPage([$this->byCode()]);
        $this->flushSession();
        $this->login('lena');
        $this->post("/portal/uebertritt/vorschlaege/{$claim->id}/zurueckziehen")->assertSessionHas('error');
        $this->flushSession();
        $this->login('gina');
        $this->post("/portal/uebertritt/vorschlaege/{$claim->id}/zurueckziehen")->assertSessionHas('success');
        $this->assertNull($this->transferId(), 'offene Übergabe mit diesem Code');
        $this->assertNull($claim->refresh()->account_id);

        $second = '7b0c1f2e-0000-4000-8000-0000000000e2';
        $this->api('POST', '/claims', $this->claimBody($second, str_repeat('z', 43)))->assertOk();
        $this->handOver([$this->byCode(['claim_id' => $second])], 'einmalwert-nummer-2')->assertStatus(202);
        $this->api('DELETE', "/claims/{$second}")->assertNoContent();
        $this->assertNull($this->transferId());
        $this->api('DELETE', "/claims/{$second}")->assertNotFound();
        $this->assertNull(app(TransitionClaims::class)->redeem($this->gina, str_repeat('z', 43)));
    }

    public function test_refused_codes_are_spent_expired_transfers_do_not_spend(): void
    {
        $this->redeemed();
        $transfer = $this->openPage([$this->byCode()]);
        $this->travel(TransitionTransfers::MINUTES)->minutes();
        $this->confirm($transfer)->assertRedirect(self::PAGE);
        $this->assertSame(TransitionClaim::REDEEMED, TransitionClaim::query()->sole()->state);
        // Der Lauf jede Minute löscht die Übergabe, der Code bleibt bis zu seiner Frist
        app(TransitionClaims::class)->prune();
        $this->assertSame([0, 1], [TransitionTransfer::query()->count(), TransitionClaim::query()->where('state', TransitionClaim::REDEEMED)->count()]);

        $transfer = $this->openPage([$this->byCode(['valid_until' => '2028-01-01'])], 'einmalwert-nummer-2');
        $this->confirm($transfer)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', false)->where('entries.0.name', null));
        $this->assertSame(TransitionClaim::SPENT, TransitionClaim::query()->sole()->state);
    }

    public function test_cancel_returns_to_the_registry_and_keeps_the_code(): void
    {
        $this->redeemed();
        $transfer = $this->openPage([$this->byCode()]);
        $this->post('/portal/uebertritt/abbrechen', ['transfer' => self::CODE_ID])->assertRedirect(self::PAGE)->assertSessionHas('error');
        $this->assertSame($transfer, $this->transferId(), 'nur die gezeigte Übergabe');
        $this->post('/portal/uebertritt/abbrechen', ['transfer' => $transfer], ['X-Inertia' => 'true'])->assertStatus(409)
            ->assertHeader('X-Inertia-Location', "https://registry.example/uebertritt/zurueck?transfer_id={$transfer}");
        $this->assertNull($this->transferId());
        $this->assertSame(TransitionClaim::REDEEMED, TransitionClaim::query()->sole()->state);
    }

    public function test_repeating_and_replacing_a_transfer(): void
    {
        $first = $this->handOver([$this->entry()])->assertStatus(202)->json('transfer_id');
        $this->assertSame($first, $this->handOver([array_reverse($this->entry(), true)])->assertStatus(202)->json('transfer_id'));
        $this->handOver([$this->entry(['valid_until' => '2027-06-30'])])->assertStatus(409);
        $this->signIn($this->anna);
        $this->get(self::PAGE."?transfer={$first}");
        $second = $this->handOver([$this->entry()], 'einmalwert-nummer-2')->assertStatus(202)->json('transfer_id');
        $this->assertSame([$second], TransitionTransfer::query()->pluck('id')->all());
        $this->confirm($first)->assertRedirect(self::PAGE);
        // eine andere Übergabe als die gezeigte bestätigt die Seite nie
        $this->get(self::PAGE."?transfer={$second}");
        $this->confirm($first)->assertRedirect(self::PAGE)->assertSessionHas('error');
        $this->confirm($second)->assertOk();

        // dieselbe Rolle mit neuer Frist ersetzt die bisherige; eine ausgesetzte hebt niemand so auf
        $transfer = $this->openPage([$this->entry(['valid_until' => '2027-06-30'])], 'einmalwert-nummer-3');
        $this->confirm($transfer)->assertOk();
        $this->assertSame(['2027-06-30'], array_column($this->api('GET', '/assignments')->json('assignments'), 'valid_until'));
        $current = RoleAssignment::query()->where('function_role', 'transition.teacher')->where('state', RoleAssignment::ACTIVE)->sole();
        app(RoleAssignments::class)->suspend($current, 'SCH-2027-1', 'test-op');
        $transfer = $this->openPage([$this->entry()], 'einmalwert-nummer-4');
        $this->confirm($transfer)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', false));
        $this->assertSame(RoleAssignment::SUSPENDED, $current->refresh()->state);
    }

    public function test_without_a_bond_ninety_days_and_renewal_per_person(): void
    {
        $this->redeemed();
        $transfer = $this->openPage([$this->byCode()]);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.bound', false)->where('entries.0.until', '2027-05-01'));
        $this->confirm($transfer)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.until', '2027-05-01'));
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        $this->assertSame('2027-05-01T22:00:00Z', $assignment->valid_until?->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->assertTrue($assignment->valid_until <= now()->addDays(90));
        $url = "/portal/schule/zuweisungen/{$assignment->id}/renew";

        // am selben Tag verlängert nichts; später nur mit Bestätigung und frischem Passkey, ohne neuen Code
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->where('guests.0.renew', null));
        $this->post($url, ['confirmed' => true])->assertSessionHas('error');
        $this->travelTo(Carbon::parse('2027-04-20T10:00:00Z'));
        $this->ident->authTime = now()->subHour()->getTimestamp();
        $this->signIn($this->anna);
        $this->post($url, ['confirmed' => true])->assertSessionHas('error');
        $this->assertSame('2027-05-01', PortalDates::lastDay($assignment->refresh()->valid_until), 'ohne frischen Passkey');
        $this->ident->authTime = null;
        $this->signIn($this->anna);
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->where('guests.0.renew', ['until' => '2027-07-18', 'lead' => false]));
        $this->post($url)->assertSessionHas('error');
        $this->post($url, ['confirmed' => true])->assertSessionHas('success');
        $this->assertSame(['2027-07-18', null], [PortalDates::lastDay($assignment->refresh()->valid_until), $assignment->sending_organization_id]);
        $this->assertSame('2027-07-18', substr((string) $this->api('GET', '/assignments')->json('assignments.0.valid_until'), 0, 10));
        $this->assertDatabaseHas('security_events', ['action' => 'ident.portal.assignment.renewed', 'target_id' => $assignment->id]);

        // nie länger als nach UT8; eine gebundene Zuweisung und eine beendete lassen sich nicht erneuern
        $this->travelTo(Carbon::parse('2027-07-10T10:00:00Z'));
        $this->ident->authTime = null;
        $this->signIn($this->anna);
        $this->post($url, ['confirmed' => true])->assertSessionHas('success');
        $this->assertSame('2027-07-31', PortalDates::lastDay($assignment->refresh()->valid_until));
        // gemeldeter Austritt: die Registry beendet sie sofort, auch nach einer Erneuerung (UT12, Ausnahme zu UT16 Nr. 8)
        $this->api('DELETE', "/assignments/{$assignment->id}", null, app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), $this->installation(), 'test')['plain'])->assertNoContent();
        $this->assertSame(RoleAssignment::REVOKED, $assignment->refresh()->state);
        $this->post($url, ['confirmed' => true])->assertSessionHas('error');
    }

    public function test_renewal_shows_the_mark_informs_and_checks_like_the_confirmation(): void
    {
        config(['ident.portal.mail' => true, 'mail.default' => 'smtp', 'mail.from.address' => 'ident@schule.example.ch']);
        Mail::fake();
        $this->gina->forceFill(['email' => 'gina@schule.example'])->save();
        $this->redeemed();
        $this->confirm($this->openPage([$this->byCode()]))->assertOk();
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        $this->travelTo(Carbon::parse('2027-04-20T10:00:00Z'));
        $this->ident->authTime = null;
        $this->signIn($this->anna);
        $mark = TransitionTransfers::mark(self::T, self::CODE_ID);   // wie auf der Seite der Bestätigung und in der Registry
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->where('guests.0.mark', $mark));
        $url = "/portal/schule/zuweisungen/{$assignment->id}/renew";
        $refused = function (string $why) use ($url, $assignment): void {
            $this->post($url, ['confirmed' => true])->assertSessionHas('error', RoleAssignments::NOT_RENEWABLE);
            $this->assertSame('2027-05-01', PortalDates::lastDay($assignment->refresh()->valid_until), $why);
        };
        Transition::query()->whereKey(self::T)->update(['sending_organizations' => json_encode([])]);
        $refused('abgebende Schulgemeinde nicht mehr gemeldet');
        Transition::query()->whereKey(self::T)->update(['sending_organizations' => json_encode([self::GEMEINDE]), 'classes' => json_encode([])]);
        $refused('Klasse nicht mehr gemeldet');
        Transition::query()->whereKey(self::T)->update(['classes' => json_encode([self::KLASSE])]);
        $this->gina->forceFill(['display_name' => null])->save();
        $refused('Konto ohne Namen');
        $this->gina->forceFill(['display_name' => 'Gina Gast'])->save();
        app(ModuleInstances::class)->setActive(new OperatorActor('test-op'), $this->installation(), false);
        $refused('Registry nicht mehr angeschlossen');
        app(ModuleInstances::class)->setActive(new OperatorActor('test-op'), $this->installation(), true);
        // jede Fassung des Steckbriefs ist neu und später freigegeben; sonst gälte noch die vorherige
        foreach (['Recht, das eine zweite Person verlangt' => ['sensitive' => true, 'approval' => true, 'inheritable' => false, 'delegable' => false], 'Recht ohne den Geltungsbereich' => ['scope_types' => ['organization']]] as $why => $ability) {
            $this->travel(2)->seconds();
            $this->manifest($ability);
            $refused($why);
        }
        $this->travel(2)->seconds();
        $this->manifest(['label' => 'Klasse im Übertritt ansehen']);

        $this->post($url, ['confirmed' => true])->assertSessionHas('success');
        $this->assertSame('2027-07-18', PortalDates::lastDay($assignment->refresh()->valid_until));
        Mail::assertSent(PortalMessageMail::class, fn (PortalMessageMail $mail): bool => $mail->hasTo('gina@schule.example') && str_contains($mail->render(), '18.07.2027') && ! str_contains($mail->render(), $mark));
        $details = (string) DB::table('security_events')->where('action', 'ident.portal.assignment.renewed')->sole()->details;
        $this->assertSame('sending_school', json_decode($details, true)['inquiry'] ?? null);
        $this->assertStringNotContainsString($mark, $details);
    }

    public function test_a_member_without_a_bond_is_offered_the_renewal_too(): void
    {
        $this->redeemed();
        $this->confirm($this->openPage([$this->byCode()]))->assertOk();
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        Membership::query()->updateOrCreate(['account_id' => $assignment->account_id, 'organization_id' => $this->schuleA->id], ['status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'manual']);
        $this->travelTo(Carbon::parse('2027-04-20T10:00:00Z'));
        $this->ident->authTime = null;
        $this->signIn($this->anna);
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->has('guests', 1)->where('guests.0.renew.until', '2027-07-18'));
        $this->post("/portal/schule/zuweisungen/{$assignment->id}/renew", ['confirmed' => true])->assertSessionHas('success');
    }

    public function test_a_bound_assignment_keeps_its_end_and_cannot_be_renewed(): void
    {
        $this->redeemed();
        $this->confirm($this->openPage([$this->byCode(['anchor_organization_id' => (string) $this->schuleB->id])]))->assertOk();
        $assignment = RoleAssignment::query()->where('function_role', 'transition.teacher')->sole();
        $this->assertSame(['2027-07-31', null], [PortalDates::lastDay($assignment->valid_until), $assignment->unbound_confirmed_at]);
        $this->post("/portal/schule/zuweisungen/{$assignment->id}/renew", ['confirmed' => true])->assertSessionHas('error');
    }

    public function test_the_registry_ends_a_single_assignment(): void
    {
        config(['ident.portal.mail' => true, 'mail.default' => 'smtp', 'mail.from.address' => 'ident@schule.example.ch']);
        Mail::fake();
        $this->confirm($this->openPage([$this->entry()]))->assertOk();
        Mail::assertSent(PortalMessageMail::class, fn (PortalMessageMail $mail): bool => $mail->hasTo('lena@schule.example'));
        $id = (string) $this->api('GET', '/assignments')->json('assignments.0.assignment_id');
        $other = $this->install($this->lena, 'pedagogy.teacher');
        $foreign = $this->issue('registry-b', 'ident:transitions.assign', $this->schuleB->name);
        $this->api('DELETE', "/assignments/{$id}", null, $foreign)->assertNotFound();
        $this->api('DELETE', "/assignments/{$other->id}")->assertNotFound();
        $this->api('DELETE', "/assignments/{$id}")->assertNoContent();
        $this->api('DELETE', "/assignments/{$id}")->assertNotFound();
        $this->assertSame(RoleAssignment::REVOKED, RoleAssignment::query()->findOrFail($id)->state);
        $this->assertSame(RoleAssignment::ACTIVE, $other->refresh()->state);
        Mail::assertSentCount(2);
        config(['ident.transitions.ends_per_day' => 1]);
        $this->api('DELETE', "/assignments/{$id}")->assertTooManyRequests();
    }

    public function test_closing_and_blocking_drop_what_is_open(): void
    {
        $this->redeemed();
        $this->handOver([$this->byCode()])->assertStatus(202);
        app(ModuleInstances::class)->setActive(new OperatorActor('test-op'), $this->installation(), false);
        $this->assertNull($this->transferId());
        app(ModuleInstances::class)->setActive(new OperatorActor('test-op'), $this->installation(), true);

        $this->handOver([$this->byCode()], 'einmalwert-nummer-2')->assertStatus(202);
        $token = ServiceAccountToken::query()->where('service_account_id', $this->installation()->service_account_id)->sole();
        app(ModuleInstances::class)->revokeToken(new OperatorActor('test-op'), $token);
        $this->assertNull($this->transferId());

        $this->token = app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), $this->installation(), 'neu')['plain'];
        $this->handOver([$this->byCode()], 'einmalwert-nummer-3')->assertStatus(202);
        $report = $this->issue('registry-m', 'ident:transitions.report');
        $this->api('PUT', '', ['transition_id' => self::T, 'organization_id' => (string) $this->schuleA->id, 'school_year' => 2027, 'state' => 'closed', 'sequence' => 2,
            'sending_organizations' => [self::GEMEINDE], 'classes' => [self::KLASSE], 'single_cases' => []], $report)->assertOk();
        $this->assertNull($this->transferId());
        $this->assertSame([TransitionClaim::SPENT, null], [TransitionClaim::query()->sole()->state, TransitionClaim::query()->sole()->account_id]);
        foreach ([['GET', '/claims'], ['GET', '/assignments'], ['DELETE', '/claims/'.self::CODE_ID]] as [$method, $path]) {
            $this->api($method, $path)->assertNotFound();
        }
    }

    public function test_foreign_unknown_and_wrong_requests_look_the_same_and_name_nothing(): void
    {
        $foreign = $this->issue('registry-b', 'ident:transitions.assign', $this->schuleB->name);
        $report = $this->issue('registry-m', 'ident:transitions.report');
        $this->api('GET', '/claims', null, $foreign)->assertNotFound();
        $this->api('POST', '/claims', $this->claimBody(), $foreign)->assertNotFound();
        $this->api('POST', '/claims', [...$this->claimBody(), 'organization_id' => (string) $this->schuleB->id], $foreign)->assertNotFound();
        $this->api('GET', '/claims', null, $report)->assertForbidden();
        $this->json('GET', self::URL.'/claims')->assertUnauthorized();

        $wrong = [
            ['/claims', $this->claimBody(expires: '2027-02-16T10:00:00Z')], ['/claims', $this->claimBody(expires: '2027-01-31T10:00:00Z')], ['/claims', $this->claimBody(expires: '2027-02-30T10:00:00Z')],
            ['/claims', [...$this->claimBody(), 'name' => 'Gina']], ['/claims', [...$this->claimBody(), 'claims' => []]],
            ['/assignments', []],
        ];
        foreach ([$this->entry(['name' => 'Lena']), $this->entry(['sub' => 'lena@schule.example']), $this->entry(['valid_until' => null]), $this->entry(['valid_until' => '2027-02-30']), $this->entry(['claim_id' => self::CODE_ID]),
            $this->entry(['scope' => ['transition_class' => self::KLASSE, 'sending_organization' => self::GEMEINDE]]), $this->entry(['scope' => ['transition' => self::T]]), $this->entry(['function_role' => 'sender'])] as $entry) {
            $wrong[] = ['/assignments', ['organization_id' => (string) $this->schuleA->id, 'nonce' => 'einmalwert-nummer-9', 'assignments' => [$entry]]];
        }
        $wrong[] = ['/assignments', ['organization_id' => (string) $this->schuleA->id, 'nonce' => 'einmalwert-nummer-9', 'assignments' => [$this->byCode(), $this->entry()]]];
        foreach ($wrong as [$path, $body]) {
            $answer = (string) $this->api('POST', $path, $body)->assertStatus(422)->getContent();
            foreach (['Gina', 'Lena', 'lena', self::KLASSE, self::CODE_ID, hash('sha256', self::CODE)] as $value) {
                $this->assertStringNotContainsString($value, $answer);
            }
        }
        $this->assertSame([0, 0], [TransitionClaim::query()->count(), TransitionTransfer::query()->count()]);
        // Das Protokoll nennt weder Code, Hashwert, Subjekt noch Kennung eines Codes
        $this->redeemed();
        $this->handOver([$this->byCode()])->assertStatus(202);
        $log = (string) DB::table('security_events')->where('action', 'like', 'ident.transition.%')->get()->toJson();
        $this->assertNotSame('[]', $log);
        foreach ([self::CODE, hash('sha256', self::CODE), self::CODE_ID, 'gina', self::KLASSE, TransitionTransfers::mark(self::T, self::CODE_ID)] as $value) {
            $this->assertStringNotContainsString($value, $log);
        }
    }

    public function test_limits_and_missing_setup(): void
    {
        config(['ident.transitions.entries_per_day' => 2]);
        $this->handOver([$this->entry(), $this->entry(['sub' => 'carl'])])->assertStatus(202);
        $this->handOver([$this->entry()], 'einmalwert-nummer-2')->assertTooManyRequests()->assertHeader('Retry-After');
        config(['ident.transitions.entries_per_day' => 100]);
        $this->installation()->forceFill(['return_url' => null])->save();
        $this->handOver([$this->entry()], 'einmalwert-nummer-2')->assertStatus(503);
        config(['app.url' => 'http://ident.example']);
        $this->api('POST', '/claims', $this->claimBody())->assertStatus(503);
        config(['ident.transitions.enabled' => false]);
        $this->api('GET', '/assignments')->assertStatus(503);
    }

    public function test_writing_scopes_stand_alone_and_tokens_last_ninety_days(): void
    {
        $add = fn (array $scopes): array => ['action' => 'add', 'instance' => 'registry-z', '--module' => 'registry', '--operator' => 'test-op', '--scope' => $scopes, '--organization' => [$this->schuleA->name]];
        $this->artisan('ident:instance', $add(['ident:transitions.assign', 'ident:transitions.report']))->assertFailed();
        $this->artisan('ident:instance', $add(['ident:transitions.assign', 'ident:access.state']))->assertFailed();
        try {
            app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), $this->installation(), 'lang', 91);
            $this->fail('Token zu lang gültig');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $configure = fn (string $url, string $name = 'registry-a') => $this->artisan('ident:instance', ['action' => 'configure', 'instance' => $name, '--operator' => 'test-op', '--return' => $url]);
        foreach (['http://registry.example/x', 'https://a@registry.example/x', 'https://registry.example/x?y=1', 'https://registry.example/x#y'] as $url) {
            $configure($url)->assertFailed();
        }
        $configure('https://registry.example:8443/uebertritt')->assertSuccessful();
        $this->assertSame('https://registry.example:8443/uebertritt', $this->installation()->return_url);
        $this->issue('registry-m', 'ident:transitions.report');
        $configure('https://registry.example/uebertritt', 'registry-m')->assertFailed();
    }

    public function test_only_what_the_page_showed_comes_out(): void
    {
        $lock = ['account_id' => $this->lena->id, 'cause' => 'locked', 'created_at' => now()];
        DB::table('account_locks')->insert($lock);
        $this->staff('carl', 'Carl Kollege', $this->schuleA);
        $transfer = $this->openPage([$this->entry(), $this->entry(['sub' => 'carl']), $this->entry(['sub' => 'carl', 'valid_until' => '2027-06-30'])]);
        $shown = (string) $this->sealed();
        DB::table('account_locks')->delete();
        // Lena ist inzwischen möglich, stand aber ohne Namen auf der Seite; Carl steht zweimal in der Übergabe
        $this->confirm($transfer, [0, 1, 2], 'gefälscht')->assertRedirect(self::PAGE)->assertSessionHas('error');
        $this->confirm($transfer, [0, 1, 2], $shown)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', false)->where('entries.0.name', null)
            ->where('entries.1.possible', true)->where('entries.2.possible', false));
        $this->assertSame(['2027-07-31'], array_column($this->api('GET', '/assignments')->json('assignments'), 'valid_until'));

        // Ersetzen steht auf der Seite und im Protokoll
        $transfer = $this->openPage([$this->entry(['sub' => 'carl', 'valid_until' => '2027-06-30'])], 'einmalwert-nummer-2');
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.replaced', true));
        $this->assertFalse($this->audited('ident.portal.assignment.revoked'));
        $this->confirm($transfer)->assertOk();
        $this->assertTrue($this->audited('ident.portal.assignment.revoked'));
    }

    public function test_what_was_shown_belongs_to_the_person_and_covers_replacements(): void
    {
        $transfer = $this->openPage([$this->entry()]);
        $anna = (string) $this->sealed();
        $this->signIn($this->beat);
        $this->get(self::PAGE."?transfer={$transfer}");
        $this->confirm($transfer, [0], $anna)->assertRedirect(self::PAGE)->assertSessionHas('error');
        // Nach dem Anzeigen entsteht dieselbe Rolle auf einem anderen Weg: nie ohne Hinweis ersetzen
        $shown = (string) $this->sealed();
        $other = $this->install($this->lena, 'transition.teacher');
        $other->forceFill(['scopes' => ['transition' => self::T, 'transition_class' => self::KLASSE], 'valid_until' => '2027-05-31 22:00:00'])->save();
        $this->confirm($transfer, [0], $shown)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.possible', false));
        $this->assertSame([$other->id], RoleAssignment::query()->where('function_role', 'transition.teacher')->where('state', RoleAssignment::ACTIVE)->pluck('id')->all());

        // Ein gescheiterter Ersatz lässt die bisherige stehen; der zweite Eintrag ersetzt sie richtig
        $transfer = $this->openPage([$this->entry(['valid_until' => '2027-08-30']), $this->entry(['valid_until' => '2027-06-30'])], 'einmalwert-nummer-2');
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.possible', false)->where('entries.1.possible', true)->where('entries.1.replaced', true));
        $this->confirm($transfer, [0, 1])->assertOk();
        $this->assertSame(RoleAssignment::REVOKED, $other->refresh()->state);
        $this->assertSame(['2027-06-30'], array_column($this->api('GET', '/assignments')->json('assignments'), 'valid_until'));
    }

    public function test_only_a_redeemed_code_can_be_refused_and_reading_is_logged_with_the_count(): void
    {
        $this->api('POST', '/claims', $this->claimBody())->assertOk();
        $this->openPage([$this->byCode()]);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.possible', false)->where('entries.0.refusable', false));
        app(TransitionClaims::class)->redeem($this->gina, self::CODE);
        $this->openPage([$this->byCode(['valid_until' => '2028-01-01'])], 'einmalwert-nummer-2');
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('entries.0.possible', false)->where('entries.0.refusable', true));

        $this->api('GET', '/claims')->assertOk();
        $row = (string) json_encode(DB::table('security_events')->where('action', 'ident.transition.claims_read')->get());
        foreach ([self::T, (string) $this->schuleA->id, 'accepted', 'count'] as $value) {
            $this->assertStringContainsString($value, $row);
        }
    }

    public function test_a_transfer_ends_when_the_instance_loses_the_school(): void
    {
        $transfer = $this->openPage([$this->entry()]);
        $shown = (string) $this->sealed();
        DB::table('module_instance_organizations')->where('instance_id', $this->installation()->id)->delete();
        $this->confirm($transfer, [0], $shown)->assertRedirect(self::PAGE);
        $this->page(self::PAGE, 'transition/confirm', fn (AssertableInertia $p) => $p->where('state', 'expired'));
    }

    public function test_pupils_do_not_redeem_and_tries_are_limited(): void
    {
        $this->api('POST', '/claims', $this->claimBody())->assertOk();
        $this->install($this->staff('kim', 'Kim Kind', $this->schuleB), 'pupil', $this->schuleB);
        $this->login('kim');
        $this->post('/portal/uebertritt/einloesen', ['code' => self::CODE])->assertRedirect(route('portal.transition.redeem'))->assertSessionHas('error');
        $this->assertSame(TransitionClaim::OPEN, TransitionClaim::query()->sole()->state);
        for ($i = 1; $i < 10; $i++) {
            $this->post('/portal/uebertritt/einloesen', ['code' => str_repeat('x', 43)])->assertRedirect(route('portal.transition.redeem'));
        }
        $this->post('/portal/uebertritt/einloesen', ['code' => str_repeat('x', 43)])->assertTooManyRequests();
    }

    /** Fester Wert, damit Registry und Ident dasselbe Kennzeichen zeigen (SP23, UT16). */
    public function test_the_check_mark_follows_the_shared_rule(): void
    {
        $bytes = substr(hash('sha256', 'eduksx-transition-check:v1:'.self::T.':'.self::KLASSE, true), 0, 5);
        $value = 0;
        foreach (str_split($bytes) as $byte) {
            $value = $value * 256 + ord($byte);
        }
        $expected = '';
        for ($i = 0; $i < 8; $i++) {
            $expected = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[$value % 32].$expected;
            $value = intdiv($value, 32);
        }
        $this->assertSame(substr($expected, 0, 4).'-'.substr($expected, 4), TransitionTransfers::mark(self::T, self::KLASSE));
    }
}
