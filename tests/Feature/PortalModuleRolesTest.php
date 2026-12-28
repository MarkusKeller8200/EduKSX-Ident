<?php

namespace Tests\Feature;

use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\ModuleAssignment;
use App\Models\RoleSuspension;
use EduKSX\Core\Testing\FakeIdent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ModuleRoleFixtures;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Rollen im Modul im Schulportal (#183, KONZEPT-ROLLEN §8m VM3, VM5, VM9, VM12, VM13). Nur erfundene Daten. */
class PortalModuleRolesTest extends TestCase
{
    use ModuleRoleFixtures, PortalFixtures, RefreshDatabase {
        PortalFixtures::setUp insteadof ModuleRoleFixtures;
        PortalFixtures::setUp as private portalSetUp;
    }

    private const PAGE = '/portal/schule/modulrollen';

    protected function setUp(): void
    {
        $this->portalSetUp();
        $this->setUpModuleRoles();
        foreach (['admin' => 'Alma Admin', 'owner' => 'Olga Verantwortlich', 'granter' => 'Gina Vergibt', 'teacher' => 'Tim Lehrt'] as $who => $name) {
            $this->{$who}->update(['issuer' => FakeIdent::ISSUER, 'display_name' => $name]);
        }
        $this->release();
    }

    /** @return array<string, mixed> Zeile der Seite zu einer Zuweisung oder Aussetzung */
    private function row(ModuleAssignment|RoleSuspension $of): array
    {
        return collect($this->get(self::PAGE)->assertOk()->inertiaProps('rows'))->firstWhere('id', $of->id) ?? $this->fail('Zeile fehlt');
    }

    private function send(ModuleAssignment|RoleSuspension $row, string $action): string
    {
        $response = $this->post(self::PAGE.'/'.($row instanceof ModuleAssignment ? 'zuweisung' : 'aussetzung')."/{$row->id}/{$action}")->assertRedirect();

        return (string) ($response->getSession()->get('error') ?? $response->getSession()->get('success'));
    }

    public function test_grant_shows_in_the_portal_and_ends_there(): void
    {
        $this->assertSame('assigned', $this->step('assign', $this->teacher, 'editor'));
        $row = $this->assignment($this->teacher);
        $this->signIn($this->admin);

        $this->page(self::PAGE, 'school/module-roles', fn (AssertableInertia $p) => $p->has('rows', 1)->where('rows.0.person', 'Tim Lehrt')->where('rows.0.role', 'editor')
            ->where('rows.0.by', 'Gina Vergibt')->where('rows.0.rights', ['Begriffe bearbeiten', 'Begriffe lesen'])->where('rows.0.steps', ['withdraw'])->has('acts', 1)->etc());
        $this->assertContains('/portal/schule/modulrollen', collect($this->get(self::PAGE)->inertiaProps('nav'))->flatMap(fn (array $a) => array_column($a['pages'], 'href'))->all());
        $this->assertStringContainsString('entzogen', $this->send($row, 'withdraw'));
        $this->assertSame(ModuleAssignment::ENDED, $row->refresh()->state);
        $event = DB::table('security_events')->where('action', 'ident.module_role.revoked')->latest('id')->first();
        $this->assertNull($event->reason, 'kein Schritt des Betriebs');
        $this->assertStringContainsString('portal/', (string) $event->details);
        $this->assertStringContainsString('nicht mehr offen', $this->send($row, 'withdraw'));
    }

    public function test_far_reaching_role_waits_for_an_independent_second_person(): void
    {
        $this->assertSame('requested', $this->step('assign', $this->teacher, 'lead'));
        $row = $this->assignment($this->teacher, 'lead');
        $this->assertSame([], $this->roles($this->teacher) === ['editor', 'reader'] ? [] : ['Rolle wirkt schon']);
        // seit gestern in der Funktion: noch nicht (MX22)
        $this->signIn($this->anna);
        $this->assertSame(['reject'], $this->row($row)['steps']);
        $this->assertStringContainsString('seit mindestens 7 Tagen', $this->send($row, 'approve'));
        $this->assertTrue($this->audited('ident.module_role_refused', 'denied'));
        // die Verwaltung des Moduls nie
        $this->signIn($this->admin);
        $this->assertSame(['approve', 'reject'], $this->row($row)['steps']);
        $this->assertStringContainsString('gilt ab sofort', $this->send($row, 'approve'));
        $this->assertContains('lead', $this->roles($this->teacher));
        $this->assertSame($this->admin->id, $row->refresh()->approved_by);
    }

    public function test_reject_and_confirm_a_suspension_and_lift_it(): void
    {
        $this->assertSame('requested', $this->step('suspend', $this->teacher, 'editor', 60, 'long_absence'));
        $row = $this->suspension($this->teacher);
        $this->signIn($this->owner);
        $this->assertSame('längere Abwesenheit', $this->row($row)['reason']);
        $this->assertStringContainsString('ausgesetzt', $this->send($row, 'approve'));
        $this->assertSame(['reader'], $this->roles($this->teacher));
        $this->assertStringContainsString('aufgehoben', $this->send($row, 'withdraw'));
        $this->assertSame(['editor', 'reader'], $this->roles($this->teacher));

        $this->step('assign', $this->teacher, 'lead');
        $this->assertSame('Antrag abgelehnt.', $this->send($this->assignment($this->teacher, 'lead'), 'reject'));
        $this->assertNotContains('lead', $this->roles($this->teacher));
    }

    public function test_nobody_decides_about_themselves_and_other_schools_stay_hidden(): void
    {
        $this->step('assign', $this->teacher, 'editor');
        $row = $this->assignment($this->teacher);
        $this->give($this->teacher, 'governance.data_owner', $this->admin);
        $this->signIn($this->teacher);
        $shown = $this->row($row);
        $this->assertSame([], $shown['steps']);
        $this->assertStringContainsString('Sie selbst', $shown['hint']);
        $this->assertStringContainsString('eigenen Person', $this->send($row, 'withdraw'));
        $this->assertSame(ModuleAssignment::ACTIVE, $row->refresh()->state);

        $stranger = $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $this->install($stranger, 'org_admin', $this->schuleB);
        $this->schuleB->update(['portal_enabled_at' => now()]);
        $this->signIn($stranger, $this->schuleB);
        $this->page(self::PAGE, 'school/module-roles', fn (AssertableInertia $p) => $p->has('rows', 0)->has('acts', 0)->etc());
        $this->post(self::PAGE."/zuweisung/{$row->id}/withdraw")->assertNotFound();
    }

    public function test_readers_see_the_list_without_reasons_and_steps(): void
    {
        $this->step('suspend', $this->teacher, 'editor', 10);
        $auditor = $this->staff('rita', 'Rita Revision', $this->schuleA);
        $this->install($auditor, 'governance.auditor');
        $this->signIn($auditor);
        $row = $this->row($this->suspension($this->teacher));
        $this->assertNull($row['reason']);
        $this->assertSame([], $row['steps']);
        $this->assertStringContainsString('genehmigende Stelle', $this->send($this->suspension($this->teacher), 'withdraw'));

        // nur genehmigend: kein Überblick über Laufendes
        $president = $this->staff('petra', 'Petra Präsidium', $this->schuleA);
        $this->install($president, 'board.president');
        $this->step('assign', $this->teacher, 'lead');
        $this->signIn($president);
        $this->assertSame(['requested'], array_column($this->get(self::PAGE)->inertiaProps('rows'), 'state'));

        $plain = $this->staff('paul', 'Paul Ohne', $this->schuleA);
        $this->install($plain, 'ict.application_manager');
        $this->signIn($plain);
        $this->get(self::PAGE)->assertForbidden();
    }

    public function test_only_shown_steps_are_sighted(): void
    {
        $this->step('assign', $this->teacher, 'editor');
        $this->signIn($this->owner);
        $acts = $this->get(self::PAGE)->inertiaProps('acts');
        $this->assertTrue($acts[0]['may']);
        $this->step('revoke', $this->teacher, 'editor');   // kommt dazu, während die Seite offen ist
        $this->post(self::PAGE.'/glossary/sichten', ['steps' => array_column($acts[0]['steps'], 'id')])->assertSessionHas('success', 'Ein Schritt gesichtet.');
        $this->assertSame(['revoked'], DB::table('module_role_acts')->whereNull('sighted_at')->pluck('kind')->all());
        $this->post(self::PAGE.'/glossary/sichten', ['steps' => []])->assertSessionHasErrors('steps');

        // Datenschutz darf sichten, sonst nichts
        $officer = $this->staff('dora', 'Dora Datenschutz', $this->schuleA);
        $this->install($officer, 'governance.data_protection_officer');
        $this->signIn($officer);
        $acts = $this->get(self::PAGE)->inertiaProps('acts');
        $this->assertTrue($acts[0]['may']);
        $this->post(self::PAGE.'/glossary/sichten', ['steps' => array_column($acts[0]['steps'], 'id')])->assertSessionHas('success');
        $this->assertSame([], $this->get(self::PAGE)->inertiaProps('acts'));
        $this->assertSame(0, $this->get('/portal/schule')->inertiaProps('counts.module_roles'));
    }

    public function test_person_sees_own_roles_without_reason_or_names(): void
    {
        $this->step('assign', $this->teacher, 'lead');
        $this->step('suspend', $this->teacher, 'editor', 10, 'requested_by_person');
        $this->signInOnly($this->teacher);
        $own = $this->get('/portal')->assertOk()->inertiaProps('memberships.0.module_roles');
        $this->assertCount(1, $own, 'ein Antrag gilt noch nicht');
        $this->assertSame(['editor', 'suspended'], [$own[0]['role'], $own[0]['state']]);
        $this->assertSame(['id', 'module', 'role', 'state', 'from', 'until'], array_keys($own[0]));

        $this->signIn($this->admin);
        $membership = DB::table('memberships')->where('account_id', $this->teacher->id)->value('id');
        $this->page("/portal/schule/personen/{$membership}", 'school/person', fn (AssertableInertia $p) => $p->has('moduleRoles', 2)->etc());
    }

    public function test_school_releases_roles_in_the_portal_with_a_second_person(): void
    {
        $this->signIn($this->owner);
        $this->page('/portal/schule/module/glossary', 'school/module', fn (AssertableInertia $p) => $p->where('assignable.roles', ['editor', 'lead'])->where('assignable.granters', ['administration.clerk'])->etc());
        $change = ['roles' => ['editor', 'lead'], 'granters' => ['administration.clerk', 'pedagogy.teacher'], 'task' => 'Fachbegriffe pflegen'];
        $this->post('/portal/schule/module/glossary', ['assignable' => $change])->assertSessionHas('error');   // ohne Bestätigung der Voraussetzungen
        $this->post('/portal/schule/module/glossary', ['assignable' => [...$change, 'confirmed' => true]])->assertSessionHas('success');
        $draft = AccessConfiguration::query()->latest('version')->firstOrFail();
        $this->page("/portal/schule/zuordnungen/{$draft->id}", 'school/configuration', fn (AssertableInertia $p) => $p->where('impact.approval', true)
            ->has('impact.assignable.granters_gained', 1)->where('impact.assignable.task', 'Fachbegriffe pflegen')->etc());
        $this->post("/portal/schule/zuordnungen/{$draft->id}/submit")->assertSessionHas('success');
        $this->signIn($this->admin);
        $this->post("/portal/schule/zuordnungen/{$draft->id}/approve")->assertSessionHas('success');
        $this->assertSame(['administration.clerk', 'pedagogy.teacher'], $draft->refresh()->assignable_release['granters']);
    }

    public function test_page_stays_out_of_the_menu_while_unused(): void
    {
        config(['ident.module_roles.enabled' => false]);
        $this->signIn($this->admin);
        $nav = fn (): array => collect($this->get('/portal/schule')->inertiaProps('nav'))->flatMap(fn (array $a) => array_column($a['pages'], 'href'))->all();
        $this->assertNotContains(self::PAGE, $nav());
        $this->assertNull($this->get('/portal/schule')->inertiaProps('counts.module_roles'));
        config(['ident.module_roles.enabled' => true]);
        $this->step('suspend', $this->teacher, 'editor', 10);
        config(['ident.module_roles.enabled' => false]);
        $this->assertContains(self::PAGE, $nav(), 'eine laufende Aussetzung lässt sich weiter aufheben');
    }

    private function signInOnly(Account $account): void
    {
        $this->flushSession();
        $this->login((string) $account->subject)->assertRedirect(route('portal.home'));
    }
}
