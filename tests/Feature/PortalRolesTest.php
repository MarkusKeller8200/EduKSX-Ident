<?php

namespace Tests\Feature;

use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\OrganizationRole;
use App\Models\RoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Rollenimport (#186), eigene Rollen und Zuordnung je Modul (#187). */
class PortalRolesTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    public function test_import_shows_a_preview_and_then_grants(): void
    {
        $this->staff('carla', 'Carla Beispiel', $this->schuleA);
        $this->staff('dora', 'Dora Doppelt', $this->schuleA);
        $this->staff('dora2', 'Dora Doppelt', $this->schuleA);
        $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $this->signIn($this->anna);
        $rows = [
            ['person' => 'carla@schule.example', 'role' => 'pedagogy.teacher', 'from' => null, 'until' => '31.07.2099', 'basis' => null],
            ['person' => 'Carla Beispiel', 'role' => 'administration.clerk', 'from' => null, 'until' => now()->addMonths(2)->toDateString(), 'basis' => null],
            ['person' => 'Dora Doppelt', 'role' => 'pedagogy.teacher'],
            ['person' => 'fremd@schule.example', 'role' => 'pedagogy.teacher'],
            ['person' => 'niemand@schule.example', 'role' => 'pedagogy.teacher'],
            ['person' => 'carla@schule.example', 'role' => 'Hauswart auf dem Mond'],
            ['person' => 'dora2@schule.example', 'role' => 'pedagogy.teacher', 'until' => '31.02.2027'],
            ['person' => 'anna@schule.example', 'role' => 'pedagogy.teacher'],
            ['person' => 'CARLA@schule.example', 'role' => 'pedagogy.teacher'],
        ];
        $status = ['ok', 'request', 'error', 'error', 'error', 'error', 'error', 'error', 'error'];

        $this->page('/portal/schule/import', 'school/import', fn (AssertableInertia $p) => $p->where('result', null)->has('roles'));
        $result = $this->post('/portal/schule/import', ['rows' => $rows])->assertOk()->inertiaProps('result');
        $this->assertSame($status, array_column($result['rows'], 'status'));
        $this->assertFalse($result['applied']);
        $this->assertSame($result['rows'][3]['message'], $result['rows'][4]['message'], 'fremd und unbekannt sehen gleich aus');
        $this->assertSame(['31.02.2027', '1.8.27', '31.07.2099'], [$result['rows'][6]['until'], ...array_values(array_intersect_key($this->post('/portal/schule/import', ['rows' => [[...$rows[0], 'from' => '1.8.27']]])->inertiaProps('result')['rows'][0], ['from' => 1, 'until' => 1]))], 'die Fehlerdatei verliert keine Angabe');
        $this->assertDatabaseCount('role_assignments', 2);

        $result = $this->post('/portal/schule/import', ['rows' => $rows, 'apply' => true])->assertOk()->inertiaProps('result');
        $this->assertTrue($result['applied']);
        $this->assertSame($status, array_column($result['rows'], 'status'));
        $this->assertDatabaseCount('role_assignments', 4);
        $this->assertSame('same', $this->post('/portal/schule/import', ['rows' => [$rows[0]]])->inertiaProps('result')['rows'][0]['status']);
        $this->assertTrue($this->audited('ident.portal.import.assignments'));
    }

    public function test_import_reports_long_cells_per_row_and_allows_a_later_period(): void
    {
        $this->staff('carla', 'Carla Beispiel', $this->schuleA);
        $this->signIn($this->anna);
        $first = ['person' => 'carla@schule.example', 'role' => 'pedagogy.teacher', 'until' => now()->addDays(20)->toDateString(), 'basis' => 'V-1'];
        $rows = [$first, [...$first, 'from' => now()->addDays(21)->toDateString(), 'until' => null], [...$first, 'from' => now()->addDays(10)->toDateString()], [...$first, 'basis' => str_repeat('x', 101)]];
        $result = $this->post('/portal/schule/import', ['rows' => $rows, 'apply' => true])->assertOk()->inertiaProps('result');
        $this->assertSame(['ok', 'ok', 'error', 'error'], array_column($result['rows'], 'status'));
        $this->assertSame('V-1', $result['rows'][0]['basis']);
        $this->assertStringContainsString('100 Zeichen', $result['rows'][3]['message']);
        $result = $this->post('/portal/schule/rollen/import', ['rows' => [['name' => str_repeat('x', 201), 'parent' => 'pedagogy.teacher'], ['name' => 'Fachschaft', 'parent' => 'pedagogy.teacher']]])->assertOk()->inertiaProps('result');
        $this->assertSame(['error', 'ok'], array_column($result['rows'], 'status'));
    }

    public function test_import_has_a_limit(): void
    {
        $this->signIn($this->anna);
        $this->post('/portal/schule/import', ['rows' => array_fill(0, 501, ['person' => 'x', 'role' => 'y'])])->assertSessionHasErrors('rows');
        $this->post('/portal/schule/import', ['rows' => []])->assertSessionHasErrors('rows');
    }

    public function test_own_roles(): void
    {
        $this->signIn($this->anna);
        $this->post('/portal/schule/rollen', ['name' => 'Klassenlehrperson Oberstufe', 'parent' => 'pedagogy.teacher'])->assertSessionHas('success');
        $role = OrganizationRole::query()->sole();
        $this->assertStringStartsWith('org.', $role->role_key);
        $this->page('/portal/schule/rollen', 'school/roles', fn (AssertableInertia $p) => $p->where('roles', fn ($roles) => collect($roles)->contains(fn ($r) => $r['label'] === 'Klassenlehrperson Oberstufe' && $r['custom']
            && $r['effects'][0]['rights'] === ['Begriffe lesen'])));
        $this->post("/portal/schule/rollen/{$role->role_key}/umbenennen", ['name' => 'Klassenleitung'])->assertSessionHas('success');
        $this->assertSame('Klassenleitung', $role->refresh()->name);
        $this->post('/portal/schule/rollen', ['name' => 'klassenleitung', 'parent' => 'pedagogy.teacher'])->assertSessionHas('error');
        $this->assertSame(1, OrganizationRole::query()->count());
        $this->post('/portal/schule/rollen', ['name' => 'Fachschaft', 'parent' => 'pedagogy.teacher'])->assertSessionHas('success');
        $second = OrganizationRole::query()->where('name', 'Fachschaft')->sole();
        $this->post("/portal/schule/rollen/{$second->role_key}/umbenennen", ['name' => 'Klassenleitung'])->assertSessionHas('error');
        $this->assertSame('Fachschaft', $second->refresh()->name);
        $this->post("/portal/schule/rollen/{$role->role_key}/archivieren")->assertSessionHas('success');
        $this->assertNotNull($role->refresh()->archived_at);
        $this->post('/portal/schule/rollen', ['name' => 'Zweite Admin', 'parent' => 'org_admin'])->assertSessionHas('error');
        $this->post('/portal/schule/rollen/org.pedagogy.gibt_es_nicht/archivieren')->assertNotFound();
    }

    public function test_own_roles_from_a_list(): void
    {
        $this->signIn($this->anna);
        $rows = [['name' => 'Fachlehrperson Musik', 'parent' => 'pedagogy.teacher'], ['name' => 'Fachlehrperson Musik', 'parent' => 'pedagogy.teacher'], ['name' => '', 'parent' => 'pedagogy.teacher'], ['name' => 'Etwas', 'parent' => 'gibt.es.nicht']];
        $this->page('/portal/schule/rollen/import', 'school/import-roles');
        $preview = $this->post('/portal/schule/rollen/import', ['rows' => $rows])->assertOk()->inertiaProps('result');
        $this->assertSame(['ok', 'same', 'error', 'error'], array_column($preview['rows'], 'status'));
        $this->assertSame(0, OrganizationRole::query()->count());
        $this->post('/portal/schule/rollen/import', ['rows' => $rows, 'apply' => true])->assertOk();
        $this->assertSame(1, OrganizationRole::query()->count());
    }

    public function test_mapping_without_protected_rights_is_published_by_one_person(): void
    {
        $this->signIn($this->owner());
        $this->page('/portal/schule/module', 'school/modules', fn (AssertableInertia $p) => $p->has('modules', 1)->where('modules.0.ready', true));
        $this->page('/portal/schule/module/glossary', 'school/module', fn (AssertableInertia $p) => $p->where('moduleRoles', fn ($r) => collect($r)->pluck('key')->contains('reader')));
        $this->post('/portal/schule/module/glossary', ['changes' => []])->assertSessionHas('error');
        $response = $this->post('/portal/schule/module/glossary', ['changes' => ['pedagogy.principal' => ['reader']]]);
        $draft = AccessConfiguration::query()->latest('version')->firstOrFail();
        $response->assertRedirect(route('portal.config', $draft->id))->assertSessionHas('success');
        $this->page("/portal/schule/zuordnungen/{$draft->id}", 'school/configuration', fn (AssertableInertia $p) => $p->where('impact.approval', false)->where('impact.roles.0.gained', ['Begriffe lesen'])->where('configuration.own', true));
        $this->post("/portal/schule/zuordnungen/{$draft->id}/publish")->assertSessionHas('success');
        $this->assertSame(AccessConfiguration::PUBLISHED, $draft->refresh()->state);
    }

    public function test_mapping_with_protected_rights_needs_a_second_person(): void
    {
        $this->signIn($this->owner());
        $this->post('/portal/schule/module/glossary', ['changes' => ['pedagogy.principal' => ['exporter']]])->assertSessionHas('success');
        $draft = AccessConfiguration::query()->latest('version')->firstOrFail();
        $this->post("/portal/schule/zuordnungen/{$draft->id}/publish")->assertSessionHas('error');
        $this->post("/portal/schule/zuordnungen/{$draft->id}/submit")->assertSessionHas('success');
        $this->post("/portal/schule/zuordnungen/{$draft->id}/approve")->assertSessionHas('error');
        $this->signIn($this->beat);
        $this->page('/portal/schule/antraege', 'school/requests', fn (AssertableInertia $p) => $p->has('configurations', 1)->where('configurations.0.own', false));
        $this->post("/portal/schule/zuordnungen/{$draft->id}/approve")->assertSessionHas('success');
        $this->assertSame(AccessConfiguration::PUBLISHED, $draft->refresh()->state);
        $this->page("/portal/schule/zuordnungen/{$draft->id}", 'school/configuration', fn (AssertableInertia $p) => $p->where('configuration.open', false)->where('impact', null));
    }

    public function test_drafts_of_other_schools_do_not_exist(): void
    {
        $this->signIn($this->owner());
        $this->post('/portal/schule/module/glossary', ['changes' => ['pedagogy.principal' => ['reader']]]);
        $draft = AccessConfiguration::query()->latest('version')->firstOrFail();
        $other = $this->staff('berta', 'Berta Beispiel', $this->schuleB);
        $this->install($other, organization: $this->schuleB);
        $this->schuleB->update(['portal_enabled_at' => now()]);
        $this->signIn($other, $this->schuleB);
        $this->get("/portal/schule/zuordnungen/{$draft->id}")->assertNotFound();
        $this->post("/portal/schule/zuordnungen/{$draft->id}/discard")->assertNotFound();
        $this->assertSame(1, RoleAssignment::query()->where('organization_id', $this->schuleB->id)->count());
    }

    public function test_audit_shows_the_steps_of_the_school_and_of_the_operator(): void
    {
        $this->signIn($this->anna);
        $this->post('/portal/schule/rollen', ['name' => 'Klassenleitung', 'parent' => 'pedagogy.teacher']);
        $this->artisan('ident:organization', ['name' => 'Schule Rollen A', '--canton' => 'ZH', '--operator' => 'test-op'])->assertSuccessful();
        $this->get('/portal/schule/protokoll')->assertForbidden();
        $this->page('/portal/schule/betrieb', 'school/operator-steps', fn (AssertableInertia $p) => $p->where('entries.0.action', 'Angaben der Schule geändert')->has('entries', 1));
        $auditor = $this->staff('rita', 'Rita Revision', $this->schuleA);
        $this->install($auditor, 'governance.auditor');
        $this->signIn($auditor);
        $this->readAudit();
        $entries = $this->page('/portal/schule/protokoll', 'school/audit')->inertiaProps('entries');
        $found = collect($entries)->mapWithKeys(fn ($e) => [$e['action'] => $e['by']]);
        $this->assertSame('Anna Admin', $found['Eigene Rolle erstellt']);
        $this->assertSame('Betrieb', $found['Angaben der Schule geändert']);
        $this->page('/portal/schule/protokoll?art=eigene', 'school/audit', fn (AssertableInertia $p) => $p->has('entries', 1));
        $this->page('/portal/schule/protokoll?bis=2020-01-01', 'school/audit', fn (AssertableInertia $p) => $p->has('entries', 0));
        $this->assertTrue($this->audited('ident.portal.audit.viewed'));
    }

    public function test_audit_needs_purpose_and_case(): void
    {
        $auditor = $this->staff('rita', 'Rita Revision', $this->schuleA);
        $this->install($auditor, 'governance.auditor');
        $this->signIn($auditor);
        $empty = fn (AssertableInertia $p) => $p->where('purpose', null)->has('entries', 0)->has('purposes', 3);
        $this->page('/portal/schule/protokoll', 'school/audit', $empty);
        $this->assertFalse($this->audited('ident.portal.audit.viewed'), 'nichts gelesen');

        foreach ([['purpose' => 'neugier', 'case' => 'ISV-2027-1'], ['purpose' => 'incident', 'case' => 'Anna Admin'], ['purpose' => 'incident'], ['purpose' => ['incident'], 'case' => ['1']]] as $bad) {
            $this->post('/portal/schule/protokoll/zweck', $bad)->assertSessionHasErrors('purpose')->assertSessionMissing('_old_input');
        }
        $this->page('/portal/schule/protokoll', 'school/audit', $empty);

        $this->travel(11)->minutes();   // ändert nichts, darum ohne frische Bestätigung
        $this->readAudit();
        $this->page('/portal/schule/protokoll', 'school/audit', fn (AssertableInertia $p) => $p->where('purpose.case', 'ISV-2027-0042')->where('purpose.label', 'Vorfall oder Missbrauch erkennen und aufklären')->etc());
        $details = (array) json_decode((string) DB::table('security_events')->where('action', 'ident.portal.audit.viewed')->sole()->details, true);
        $this->assertSame(['incident', 'ISV-2027-0042'], [$details['purpose'], $details['case']]);

        $this->travel(60)->minutes();
        $this->page('/portal/schule/protokoll', 'school/audit', $empty);

        $this->signIn($this->anna);
        $this->post('/portal/schule/protokoll/zweck', ['purpose' => 'incident', 'case' => 'ISV-2027-0042'])->assertForbidden();
    }

    /** Die Zuordnung ändert nach der Vorlage des Core nicht der Organisations-Admin, sondern die verantwortliche Stelle. */
    private function owner(): Account
    {
        $owner = $this->staff('dana', 'Dana Daten', $this->schuleA);
        $this->install($owner, 'governance.data_owner');

        return $owner;
    }
}
