<?php

namespace Tests\Feature;

use App\Access\AccessConfigurations;
use App\Access\AccessProposals;
use App\Access\AccessRegister;
use App\Access\RoleAssignments;
use App\Instances\AccountForms;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\AccessProposal;
use App\Models\AccessProposalTransfer;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAssignment;
use App\Models\ModuleInstance;
use App\Models\RoleAssignment;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Testing\FakeIdent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ModuleRoleFixtures;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Lokal geführte Rollen als Vorschläge (#159, KONZEPT-ROLLEN §8n UE1 bis UE13, KONZEPT-IDENT IA12). Nur erfundene Daten. */
class AccessProposalsTest extends TestCase
{
    use ModuleRoleFixtures, PortalFixtures, RefreshDatabase {
        PortalFixtures::setUp insteadof ModuleRoleFixtures;
        PortalFixtures::setUp as private portalSetUp;
    }

    private const PAGE = '/portal/uebernahme';

    private const LIST = '/portal/schule/vorschlaege';

    private string $token;

    private Account $lena;

    protected function setUp(): void
    {
        $this->portalSetUp();
        config(['ident.access_proposals.enabled' => true]);
        $this->setUpModuleRoles();
        foreach (['admin', 'owner', 'granter', 'teacher'] as $who) {
            $this->{$who}->update(['issuer' => FakeIdent::ISSUER, 'display_name' => ucfirst($who).' Beispiel']);
        }
        $this->lena = $this->staff('lena', 'Lena Lehrperson', $this->schuleA);
        $this->token = $this->moduleInstance('glossary-uebergabe', 'ident:access.proposals', $this->schuleA);
        $this->artisan('ident:proposals', ['action' => 'enable', '--org' => $this->schuleA->id, '--module' => 'glossary', '--order' => 'SCH-2027-1', '--operator' => 'test-op'])->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function entry(array $override = []): array
    {
        return [...['sub' => 'lena', 'role' => 'editor', 'scopes' => ['organization' => (string) $this->schuleA->id]], ...$override];
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, mixed>  $override
     */
    private function handOver(array $entries, string $nonce = 'einmalwert-nummer-1', array $override = []): TestResponse
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/v1/access/proposals', ['organization_id' => (string) $this->schuleA->id, 'nonce' => $nonce, 'proposals' => $entries, ...$override]);
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function propose(array $entries, string $nonce = 'einmalwert-nummer-1', ?Account $by = null): TestResponse
    {
        $id = $this->handOver($entries, $nonce)->assertStatus(202)->json('transfer_id');
        $this->signIn($by ?? $this->anna);
        $this->get(self::PAGE."?transfer={$id}")->assertRedirect(self::PAGE);

        return $this->post(self::PAGE, ['transfer' => $id]);
    }

    private function proposal(string $role = 'editor', ?Account $of = null): AccessProposal
    {
        return AccessProposal::query()->where('account_id', ($of ?? $this->lena)->id)->where('role', $role)->sole();
    }

    /** @return array<string, mixed> */
    private function row(AccessProposal $proposal): array
    {
        return collect($this->get(self::LIST)->assertOk()->inertiaProps('rows'))->firstWhere('id', $proposal->id) ?? $this->fail('Zeile fehlt');
    }

    /** @param  array<string, mixed>  $data */
    private function decide(AccessProposal $proposal, string $action = 'bestaetigen', array $data = []): string
    {
        $session = $this->post(self::LIST."/{$proposal->id}/{$action}", $data)->assertRedirect()->getSession();

        return (string) ($session->get('error') ?? $session->get('success'));
    }

    /** @param  array<string, list<string>>  $changes  Zuordnung der Schule, samt Freigabe der Vergabe im Modul */
    private function map(array $changes): void
    {
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, $changes, true, $this->admin, self::ORDER, 'test-op', null,
            ['roles' => ['editor', 'lead'], 'granters' => ['administration.clerk'], 'task' => 'Fachbegriffe pflegen', 'confirmed' => true]));
    }

    /** Zuordnung, in der «pedagogy.teacher» genau die Rolle «editor» gibt. */
    private function plainTeacher(): void
    {
        $this->map(['pedagogy.teacher' => ['editor']]);
    }

    /** @param  array<string, list<string>>  $functions */
    private function secondModule(array $functions): ConnectedModule
    {
        $module = $this->connectModule('registry', ['reader']);
        $module->forceFill(['manifest' => [...$module->manifest, 'access' => [...self::access(), 'function_roles' => $functions]]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($module));
        $this->assertTrue($register->approve($module, (string) $register->pending($module)[0]->fingerprint, 'test-op'));

        return $module;
    }

    public function test_a_handover_gives_nothing_until_the_school_confirms_twice(): void
    {
        $this->plainTeacher();
        $answer = $this->handOver([$this->entry(['valid_until' => '2099-07-31']), $this->entry(['sub' => 'unbekannt'])])->assertStatus(202)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertMatchesSpec($answer->json(), 'access-proposals');
        $this->assertSame(2, $answer->json('received'), 'nie, was aus einem Eintrag wird');
        $schema = json_decode((string) file_get_contents(base_path('openapi/ident-v1.json')))->components->schemas->AccessProposals;
        $this->assertTrue((new Validator)->validate(json_decode((string) $answer->getContent()), $schema)->isValid());
        $this->assertSame(0, AccessProposal::query()->count(), 'Das Token allein genügt nie');
        $id = $answer->json('transfer_id');

        // die Kennung überdauert die Anmeldung
        $this->get(self::PAGE."?transfer={$id}")->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertRedirect(route('portal.login'));
        $this->login('anna')->assertRedirect(self::PAGE);
        $page = $this->page(self::PAGE, 'takeover', fn (AssertableInertia $p) => $p->where('state', 'ready')->where('school', $this->schuleA->name)->has('entries', 2)
            ->where('entries.0.name', 'Lena Lehrperson')->where('entries.0.cause', null)->where('entries.1.name', null)->where('entries.1.cause', 'not_member')->missing('entries.0.account'));
        $this->assertStringNotContainsString('unbekannt', (string) $page->getContent());
        $this->post(self::PAGE, ['transfer' => $id])->assertRedirect(route('portal.proposals'));
        $this->assertSame(0, AccessProposalTransfer::query()->count(), 'gilt einmal');
        $proposal = $this->proposal();
        $this->assertSame([], $this->roles($this->lena), 'Ein Vorschlag gibt keine Rechte');
        $this->assertSame(0, RoleAssignment::query()->where('account_id', $this->lena->id)->count());

        $row = $this->row($proposal);
        $this->assertSame([['key' => 'pedagogy.teacher', 'label' => $row['roles'][0]['label'], 'second_person' => false, 'basis' => false]], $row['roles']);
        $this->assertFalse($row['alone']);
        $this->assertStringContainsString('nicht nach dem bisherigen Ende', $this->decide($proposal, data: ['role' => 'pedagogy.teacher']));
        $this->assertStringContainsString('nicht nach dem bisherigen Ende', $this->decide($proposal, data: ['role' => 'pedagogy.teacher', 'until' => '2099-08-01']));
        $this->assertStringContainsString('Übernommen', $this->decide($proposal, data: ['role' => 'pedagogy.teacher', 'until' => '2099-07-31']));
        $this->assertSame(['editor'], $this->roles($this->lena), 'höchstens die Rechte wie zuvor');
        $assignment = RoleAssignment::query()->where('account_id', $this->lena->id)->sole();
        $this->assertSame([$this->anna->id, "vorschlag/{$proposal->id}", ['organization' => (string) $this->schuleA->id]], [$assignment->requested_by, $assignment->basis, $assignment->scopes]);
        // vom Vorschlag bleibt nur der Merker
        $this->assertSame([AccessProposal::CONFIRMED, null], [$proposal->refresh()->state, $proposal->valid_until]);
        $this->assertStringContainsString('nicht mehr offen', $this->decide($proposal, data: ['role' => 'pedagogy.teacher', 'until' => '2099-07-31']));
        foreach (['ident.portal.proposal.accepted', 'ident.portal.proposal.confirmed', 'ident.portal.assignment.granted'] as $action) {
            $this->assertTrue($this->audited($action), $action);
        }
        $log = DB::table('security_events')->whereIn('action', ['ident.proposal.received', 'ident.portal.proposal.accepted'])->pluck('details')->implode(' ');
        $this->assertStringNotContainsString('lena', $log);
        $this->assertStringNotContainsString($this->lena->id, $log);
        $this->assertStringNotContainsString('einmalwert', $log);
        $this->assertStringContainsString('"not_member":1', $log);
    }

    public function test_never_more_rights_than_before(): void
    {
        // die Lehrperson hat hier zusätzlich «lead»: keine Funktionsrolle, sondern höchstens die Rolle allein in diesem Modul
        $this->map(['pedagogy.teacher' => ['editor', 'lead']]);
        $this->propose([$this->entry(), $this->entry(['role' => 'lead'])])->assertRedirect(route('portal.proposals'));
        $row = $this->row($this->proposal());
        $this->assertSame([], $row['roles']);
        $this->assertStringContainsString('Begriffe veröffentlichen', $row['more'][0]['rights'][0]);
        $this->assertTrue($row['alone']);
        $this->assertStringContainsString('Stand hat sich geändert', $this->decide($this->proposal(), data: ['role' => 'pedagogy.teacher']));
        $this->assertStringContainsString('Ende', $this->decide($this->proposal()), 'immer befristet');
        $this->assertStringContainsString('Ende', $this->decide($this->proposal(), data: ['until' => now()->addMonths(13)->toDateString()]));
        $this->assertStringContainsString('Übernommen', $this->decide($this->proposal(), data: ['until' => now()->addMonths(6)->toDateString()]));
        $this->assertSame(['editor'], $this->roles($this->lena));
        $this->assertSame($this->anna->id, ModuleAssignment::query()->where('account_id', $this->lena->id)->sole()->granted_by);
        $this->assertSame(0, RoleAssignment::query()->where('account_id', $this->lena->id)->count());
        // «lead» braucht im Modul eine zweite Person: auf diesem Weg nie
        $lead = $this->row($this->proposal('lead'));
        $this->assertSame([[], false], [$lead['roles'], $lead['alone']]);

        // Vergabe im Modul abgeschaltet: dann bleibt nur ablehnen
        config(['ident.module_roles.enabled' => false]);
        $this->propose([$this->entry(['sub' => 'beat'])], 'einmalwert-nummer-2');
        $this->assertFalse($this->row($this->proposal(of: $this->beat))['alone']);
    }

    public function test_new_rights_in_another_module_block_the_function_role(): void
    {
        $this->plainTeacher();
        $this->propose([$this->entry()]);
        $this->assertCount(1, $this->row($this->proposal())['roles']);
        $other = $this->secondModule(['pedagogy.teacher' => ['reader']]);
        $row = $this->row($this->proposal());
        $this->assertSame([], $row['roles']);
        $this->assertStringContainsString('Begriffe lesen', implode(' ', $row['more'][0]['rights']));
        // hat die Person den Zugang dort schon unbefristet, ist es nichts Neues
        $this->give($this->lena, 'pedagogy.teacher', $this->anna);
        $this->assertCount(1, $this->row($this->proposal())['roles']);
        $this->assertStringContainsString('schon', $this->decide($this->proposal(), data: ['role' => 'pedagogy.teacher']));
        $this->assertSame(AccessProposal::OPEN, $this->proposal()->state);
        $other->update(['active' => false]);
    }

    public function test_a_sensitive_role_needs_a_second_person(): void
    {
        $this->map(['pedagogy.teacher' => ['exporter']]);
        $this->propose([$this->entry(['role' => 'exporter'])]);
        $this->assertTrue($this->row($this->proposal('exporter'))['roles'][0]['second_person']);
        $this->assertStringContainsString('zweite Person', $this->decide($this->proposal('exporter'), data: ['role' => 'pedagogy.teacher', 'until' => now()->addMonths(6)->toDateString()]));
        $this->assertSame([], $this->roles($this->lena));
        $request = RoleAssignment::query()->where('account_id', $this->lena->id)->sole();
        $this->assertSame(RoleAssignment::REQUESTED, $request->state);
        // beantragt ist nicht übernommen, abgelehnt auch nicht
        $shown = function (): array {
            $this->flushSession();
            $this->login('lena');

            return array_column($this->get('/portal')->inertiaProps('memberships.0.proposals'), 'state');
        };
        $this->assertSame(['requested'], $shown());
        $this->signIn($this->anna);
        $this->post("/portal/schule/zuweisungen/{$request->id}/approve")->assertRedirect();
        $this->assertSame(RoleAssignment::REQUESTED, $request->refresh()->state, 'nie dieselbe Person');
        $this->signIn($this->beat);
        $this->post("/portal/schule/zuweisungen/{$request->id}/approve")->assertRedirect();
        $this->assertSame(['exporter'], $this->roles($this->lena));
        $this->assertSame(['confirmed'], $shown());
        RoleAssignment::query()->whereKey($request->id)->update(['state' => RoleAssignment::REJECTED]);
        $this->assertSame(['rejected'], $shown());
        $this->handOver([$this->entry(['role' => 'exporter'])], 'einmalwert-nummer-2');
        $this->assertSame('rejected', app(AccessProposals::class)->rows(AccessProposalTransfer::query()->sole())[0]['cause']);
    }

    public function test_the_right_to_grant_in_the_module_counts_as_a_right(): void
    {
        // Die Schule gibt der Lehrperson zusätzlich das Vergeben im Modul: das hatte bisher niemand
        $this->publish(app(AccessConfigurations::class)->draft($this->schuleA, $this->glossary, ['pedagogy.teacher' => ['editor']], true, $this->admin, self::ORDER, 'test-op', null,
            ['roles' => ['editor'], 'granters' => ['pedagogy.teacher'], 'task' => 'Fachbegriffe pflegen', 'confirmed' => true]));
        $this->propose([$this->entry()]);
        $row = $this->row($this->proposal());
        $this->assertSame([], $row['roles']);
        $this->assertStringContainsString('Rollen im Modul vergeben', implode(' ', $row['more'][0]['rights']));
    }

    public function test_a_role_with_a_basis_asks_for_it(): void
    {
        $this->map(['external.specialist' => ['editor']]);
        $this->propose([$this->entry()]);
        $role = collect($this->row($this->proposal())['roles'])->firstWhere('key', 'external.specialist');
        $this->assertTrue($role['basis'] ?? null);
        $data = ['role' => 'external.specialist', 'until' => now()->addMonths(2)->toDateString()];
        $this->assertStringContainsString('Grundlage', $this->decide($this->proposal(), data: $data));
        $this->assertSame(AccessProposal::OPEN, $this->proposal()->state);
        $this->decide($this->proposal(), data: [...$data, 'basis' => 'V-2027-14']);
        $this->assertSame('V-2027-14', RoleAssignment::query()->where('account_id', $this->lena->id)->sole()->basis);
    }

    public function test_switching_on_again_names_the_new_order_and_revoking_drops_transfers(): void
    {
        $this->artisan('ident:proposals', ['action' => 'enable', '--org' => $this->schuleA->id, '--module' => 'glossary', '--order' => 'SCH-2027-9', '--operator' => 'zweite-op'])->assertSuccessful();
        $this->assertSame(['SCH-2027-9'], DB::table('access_proposal_openings')->pluck('order_reference')->all());

        $this->handOver([$this->entry()])->assertStatus(202);
        $instance = AccessProposalTransfer::query()->sole()->instance;
        app(ModuleInstances::class)->setActive(new OperatorActor('test-op'), $instance, false);
        $this->assertSame(0, AccessProposalTransfer::query()->count());
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('refused')]
    public function test_what_never_becomes_a_proposal(array $override, string $cause, ?string $function = null): void
    {
        if ($function !== null) {
            $this->give($this->lena, $function, $this->anna);
        }
        $this->propose([$this->entry($override), $this->entry(['sub' => 'beat'])])->assertRedirect(route('portal.proposals'));
        $this->assertSame([$this->beat->id], AccessProposal::query()->pluck('account_id')->all());
        $this->assertStringContainsString("\"{$cause}\":1", (string) DB::table('security_events')->where('action', 'ident.portal.proposal.accepted')->value('details'));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2?: string}> */
    public static function refused(): array
    {
        return [
            'unbekanntes Konto' => [['sub' => '999'], 'not_member'],
            'unbekannte Rolle' => [['role' => 'chief'], 'unknown_role'],
            'nur eine Klasse' => [['scopes' => ['class' => '3b2a1c0d-9e8f-4765-a432-10fedcba9876']], 'unknown_scope'],
            'andere Organisation' => [['scopes' => ['organization' => '3b2a1c0d-9e8f-4765-a432-10fedcba9876']], 'unknown_scope'],
            'abgelaufen' => [['valid_until' => '2020-07-31'], 'expired'],
            'auch Elternteil' => [[], 'not_eligible', 'parent.guardian'],
        ];
    }

    public function test_only_the_right_person_with_a_fresh_passkey_confirms(): void
    {
        $id = $this->handOver([$this->entry()])->json('transfer_id');
        $open = fn () => $this->get(self::PAGE."?transfer={$id}")->assertRedirect(self::PAGE);
        $this->signIn($this->owner);
        $open();
        $this->page(self::PAGE, 'takeover', fn (AssertableInertia $p) => $p->where('state', 'forbidden')->missing('entries'));
        $this->post(self::PAGE, ['transfer' => $id]);
        $this->flushSession();
        $this->login('anna', passkey: false);
        $open();
        $this->page(self::PAGE, 'takeover', fn (AssertableInertia $p) => $p->where('state', 'passkey')->missing('entries'));
        $this->signIn($this->anna);
        $open();
        $this->travel(9)->minutes();
        $this->get(self::PAGE)->assertOk();
        $this->travelBack();
        $this->travel(30)->minutes();
        $this->page(self::PAGE, 'takeover', fn (AssertableInertia $p) => $p->where('state', 'expired'));
        $this->assertSame(0, AccessProposal::query()->count());
        $this->travelBack();

        // nicht die Übergabe aus einem anderen Fenster
        $this->signIn($this->anna);
        $open();
        $this->post(self::PAGE, ['transfer' => '3b2a1c0d-9e8f-4765-a432-10fedcba9876'])->assertRedirect(self::PAGE);
        $this->assertSame(0, AccessProposal::query()->count());
        $this->post(self::PAGE.'/abbrechen', ['transfer' => $id])->assertRedirect(route('portal.home'));
        $this->assertSame(0, AccessProposalTransfer::query()->count());
    }

    public function test_nobody_decides_about_the_own_account_and_other_schools_see_nothing(): void
    {
        $this->plainTeacher();
        $this->propose([$this->entry(['sub' => 'anna']), $this->entry()]);
        $own = $this->proposal(of: $this->anna);
        $row = $this->row($own);
        $this->assertSame([true, [], false], [$row['own'], $row['roles'], $row['alone']]);
        $this->assertStringContainsString('andere Person', $this->decide($own, data: ['role' => 'pedagogy.teacher']));
        $this->assertStringContainsString('andere Person', $this->decide($own, 'ablehnen'));
        $this->assertSame(AccessProposal::OPEN, $own->refresh()->state);

        $this->signIn($this->owner);
        $this->get(self::LIST)->assertForbidden();
        $stranger = $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $this->install($stranger, 'org_admin', $this->schuleB);
        $this->schuleB->update(['portal_enabled_at' => now()]);
        $this->signIn($stranger, $this->schuleB);
        $this->page(self::LIST, 'school/proposals', fn (AssertableInertia $p) => $p->has('rows', 0)->where('total', 0));
        $this->post(self::LIST."/{$own->id}/ablehnen")->assertNotFound();
        // die Person selbst sieht es, ohne Entscheid
        $this->flushSession();
        $this->login('lena');
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->where('memberships.0.proposals.0.role', 'editor')->where('memberships.0.proposals.0.state', 'open')->etc());
    }

    public function test_rejected_stays_rejected_and_lapsed_comes_back_once(): void
    {
        $this->propose([$this->entry(), $this->entry(['sub' => 'beat'])]);
        $this->assertSame('Vorschlag abgelehnt.', $this->decide($this->proposal(), 'ablehnen'));
        $this->assertSame([AccessProposal::REJECTED, null], [$this->proposal()->state, $this->proposal()->valid_until]);
        $again = function (string $nonce): array {
            $id = $this->handOver([$this->entry(), $this->entry(['sub' => 'beat'])], $nonce)->json('transfer_id');
            $this->signIn($this->anna);
            $this->get(self::PAGE."?transfer={$id}");
            $causes = array_column($this->get(self::PAGE)->inertiaProps('entries'), 'cause');
            $this->post(self::PAGE, ['transfer' => $id])->assertRedirect(route('portal.proposals'));

            return $causes;
        };
        $this->assertSame(['rejected', 'already_open'], $again('einmalwert-nummer-2'));
        $this->assertSame(2, AccessProposal::query()->count(), 'nie ein zweiter für dasselbe Konto und dieselbe Rolle');

        $proposals = app(AccessProposals::class);
        $due = fn () => AccessProposal::query()->where('state', AccessProposal::OPEN)->update(['expires_at' => now()->subMinute()]);   // 30 Tage später
        $due();
        $this->assertGreaterThan(0, $proposals->prune());
        $this->assertSame(AccessProposal::LAPSED, $this->proposal(of: $this->beat)->state);
        $this->assertTrue($this->audited('ident.proposal.lapsed'));
        $this->assertSame(['rejected', null], $again('einmalwert-nummer-3'));
        $due();
        // auch ohne den Lauf dazwischen
        $this->assertSame(['rejected', 'lapsed'], $again('einmalwert-nummer-4'));
        $this->assertSame(AccessProposal::LAPSED, $this->proposal(of: $this->beat)->state);
        $this->travel(13)->months();
        $proposals->prune();
        $this->assertSame(0, AccessProposal::query()->count(), 'Merker nach 12 Monaten gelöscht');
    }

    public function test_same_answer_for_foreign_and_switched_off_schools(): void
    {
        $foreign = $this->handOver([$this->entry()], override: ['organization_id' => (string) $this->schuleB->id])->assertNotFound();
        $id = $this->handOver([$this->entry()])->assertStatus(202)->json('transfer_id');
        $this->artisan('ident:proposals', ['action' => 'list', '--operator' => 'test-op'])->assertSuccessful();
        $this->artisan('ident:proposals', ['action' => 'disable', '--org' => $this->schuleA->id, '--module' => 'glossary', '--order' => 'SCH-2027-2', '--operator' => 'test-op'])->assertSuccessful();
        $this->assertSame(0, AccessProposalTransfer::query()->whereKey($id)->count());
        $off = $this->handOver([$this->entry()])->assertNotFound();
        $this->assertSame($foreign->json('detail'), $off->json('detail'));
        config(['ident.access_proposals.enabled' => false]);
        $this->handOver([$this->entry()])->assertStatus(503);
    }

    public function test_repeating_replacing_and_limits(): void
    {
        $first = $this->handOver([$this->entry()])->json();
        $this->assertSame($first, $this->handOver([$this->entry()])->assertStatus(202)->json());
        $this->handOver([array_reverse($this->entry(), true)])->assertStatus(202);   // andere Reihenfolge der Felder
        $this->handOver([$this->entry(['role' => 'reader'])])->assertStatus(409);
        $second = $this->handOver([$this->entry()], 'einmalwert-nummer-2')->assertStatus(202)->json('transfer_id');
        $this->assertSame([$second], AccessProposalTransfer::query()->pluck('id')->all(), 'höchstens eine offene je Instanz und Schule');
        config(['ident.access_proposals.per_minute' => 4]);
        $this->handOver([$this->entry()], 'einmalwert-nummer-3')->assertStatus(429)->assertHeader('Retry-After');
        config(['ident.access_proposals.per_minute' => 100, 'ident.access_proposals.entries_per_day' => 200]);
        $many = array_map(fn (int $i): array => $this->entry(['sub' => "konto-{$i}"]), range(1, 199));
        $this->handOver($many, 'einmalwert-nummer-4')->assertStatus(429);
        $this->travel(11)->minutes();
        app(AccessProposals::class)->prune();
        $this->assertSame(0, AccessProposalTransfer::query()->count());
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('invalid')]
    public function test_the_schema_is_strict_and_errors_name_no_values(array $override, array $body = []): void
    {
        $answer = $this->handOver([$this->entry($override)], override: $body)->assertStatus(422);
        $this->assertStringNotContainsString('lena', (string) $answer->getContent());
        $this->assertSame(0, AccessProposalTransfer::query()->count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1?: array<string, mixed>}> */
    public static function invalid(): array
    {
        return [
            'Name' => [['name' => 'Lena Lehrperson']],
            'Adresse als Subjekt' => [['sub' => 'lena@schule.example']],
            'Funktionsrolle' => [['function_role' => 'pedagogy.teacher']],
            'einzelnes Kind' => [['scopes' => ['pupil' => 'abc']]],
            'Übertritt' => [['scopes' => ['transition_case' => 'abc']]],
            'ohne Bereich' => [['scopes' => []]],
            'Tag, den es nicht gibt' => [['valid_until' => '2027-02-30']],
            'leer' => [[], ['proposals' => []]],
            'kurzer Einmalwert' => [[], ['nonce' => 'kurz']],
            'weiteres Feld' => [[], ['reason' => 'x']],
        ];
    }

    public function test_leaving_the_school_removes_open_proposals_and_the_scope_stands_alone(): void
    {
        $this->propose([$this->entry()]);
        DB::transaction(fn () => app(RoleAssignments::class)->endMembership($this->lena->id, $this->schuleA->id, 'test-op'));
        $this->assertSame(0, AccessProposal::query()->count());

        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'gemischt', '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => ['ident:access.proposals', 'ident:access.state'], '--organization' => [$this->schuleA->name]])->assertFailed();
        $state = $this->moduleInstance('glossary-stand', 'ident:access.state', $this->schuleA);
        $this->withHeader('Authorization', "Bearer {$state}")->postJson('/api/v1/access/proposals', [])->assertForbidden();
    }

    /** #246 (UE5): Die Übergabe nennt je Konto die Schule; ein Modul, das sie nicht führt, übergibt nichts. */
    public function test_a_module_without_the_school_at_the_account_hands_over_nothing(): void
    {
        $known = $this->handOver([$this->entry()], override: ['organization_id' => (string) $this->schuleB->id])->assertNotFound();
        $this->propose([$this->entry()]);
        $forms = app(AccountForms::class);
        $instance = ModuleInstance::query()->where('name', 'glossary-uebergabe')->sole();
        $this->assertRefused(fn () => $forms->request($instance, ModuleInstance::FORM_ACCOUNT, false, $this->admin, 'test-op'), 'Zuerst die Instanz «glossary-uebergabe» entfernen');

        // Stand, wie ihn ein Wechsel auf einem anderen Weg hinterliesse: Auch dann nimmt Ident nichts an
        $this->glossary->forceFill(['account_form' => ModuleInstance::FORM_ACCOUNT])->save();
        $refused = $this->handOver([$this->entry()], 'einmalwert-nummer-9')->assertNotFound();
        $this->assertSame($known->json('detail'), $refused->json('detail'));
        $this->assertSame(0, AccessProposalTransfer::query()->count());
        $this->assertSame([], $this->row($this->proposal())['roles'], 'ein offener Vorschlag führt zu nichts mehr');
        $this->glossary->forceFill(['account_form' => ModuleInstance::FORM_ORGANIZATION])->save();

        app(ModuleInstances::class)->remove(new OperatorActor('test-op'), $instance);
        $this->moduleInstance('glossary-stand', 'ident:access.state', $this->schuleA);
        $other = ModuleInstance::query()->where('name', 'glossary-stand')->sole();
        $forms->request($other, ModuleInstance::FORM_ACCOUNT, false, $this->admin, 'test-op');
        $forms->approve($other, $this->owner, 'zweite-op');
        $this->assertSame([0, 0], [AccessProposal::query()->count(), DB::table('access_proposal_openings')->count()]);

        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'glossary-neu', '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => ['ident:access.proposals'], '--organization' => [$this->schuleA->name]])->assertFailed();
        $this->artisan('ident:proposals', ['action' => 'enable', '--org' => $this->schuleA->id, '--module' => 'glossary', '--order' => 'SCH-2027-3', '--operator' => 'test-op'])->assertFailed();
    }

    private function assertRefused(callable $step, string $message): void
    {
        try {
            $step();
        } catch (ProblemException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail('nicht abgewiesen');
    }
}
