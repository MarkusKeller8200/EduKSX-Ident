<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use App\Portal\InfoPages;
use App\Portal\PortalOperators;
use App\Portal\PortalSitemap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Betreiberbereich (#188), Pflichtseiten und Sitemap (#190). */
class PortalOperatorTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    public function test_operators_come_only_from_the_configuration(): void
    {
        [$a, $b] = [$this->anna, $this->beat];
        foreach (['' => null, "op-a:{$a->id}" => 'op-a', "OP-A:{$a->id}, x:kaputt" => 'OP-A', "portal:{$a->id}" => null, "op-a:{$a->id},op-b:{$a->id}" => null, "op-a:{$a->id},OP-A:{$b->id}" => null] as $value => $code) {
            $this->operators($value);
            $this->assertSame($code, PortalOperators::code($a), (string) $value);
        }
        $this->operators('');
        $this->login('anna');
        $this->get('/portal/betrieb')->assertForbidden();
        $this->operators("op-a:{$a->id}");
        $this->page('/portal/betrieb', 'operator/overview', fn (AssertableInertia $p) => $p->where('counts.organizations', 2)->where('counts.enabled', 1)->where('counts.without_admin', 1)->where('code', 'op-a'));
    }

    public function test_operator_needs_the_passkey_and_a_fresh_confirmation(): void
    {
        $this->operators("op-a:{$this->anna->id}");
        $this->login('anna', passkey: false);
        $this->get('/portal/betrieb')->assertRedirect(route('portal.home'));
        $this->operator($this->anna);
        $this->travel(11)->minutes();
        $this->post('/portal/betrieb/schulen', ['name' => 'Schule Neu'])->assertSessionHas('error');
        $this->assertDatabaseMissing('organizations', ['name' => 'Schule Neu']);
    }

    public function test_organizations(): void
    {
        $this->operator($this->anna);
        $response = $this->post('/portal/betrieb/schulen', ['name' => ' Schule  Neu ', 'canton' => 'ZH']);
        $new = Organization::query()->where('name', 'Schule Neu')->sole();
        $response->assertRedirect(route('portal.operator.organization', $new->id));
        $this->post('/portal/betrieb/schulen', ['name' => 'schule neu'])->assertSessionHas('error');
        $this->post("/portal/betrieb/schulen/{$new->id}", ['name' => 'Schule Umbenannt', 'canton' => 'ZH'])->assertSessionHas('success');
        $this->assertSame($new->id, Organization::findByInstitution('schule neu')?->id);
        $this->post("/portal/betrieb/schulen/{$new->id}/schreibweisen", ['alias' => 'Schule Rollen A'])->assertSessionHas('error');
        $this->post("/portal/betrieb/schulen/{$new->id}/schreibweisen", ['alias' => 'SNU'])->assertSessionHas('success');
        $alias = $new->aliases()->where('alias', 'SNU')->sole();
        $this->page("/portal/betrieb/schulen/{$new->id}", 'operator/organization', fn (AssertableInertia $p) => $p->has('aliases', 2)->where('organization.name', 'Schule Umbenannt'));
        $this->post("/portal/betrieb/schulen/{$new->id}/schreibweisen/{$alias->id}/entfernen")->assertSessionHas('success');
        $this->assertModelMissing($alias);
        $this->page('/portal/betrieb/schulen', 'operator/organizations', fn (AssertableInertia $p) => $p->has('organizations', 3));

        $this->post("/portal/betrieb/schulen/{$new->id}/portal", ['enabled' => true, 'order' => 'A-1'])->assertSessionHasErrors(['notice_url', 'notice_version']);
        $this->post("/portal/betrieb/schulen/{$new->id}/portal", ['enabled' => true, 'notice_url' => 'https://neu.example/ds', 'notice_version' => '2026-12', 'order' => 'A-1'])->assertSessionHas('success');
        $this->assertNotNull($new->refresh()->portal_enabled_at);
        $this->post("/portal/betrieb/schulen/{$new->id}/portal", ['enabled' => false, 'order' => 'A-2'])->assertSessionHas('success');
        $this->assertNull($new->refresh()->portal_enabled_at);
        $this->assertDatabaseHas('security_events', ['action' => 'ident.portal_enabled', 'organization_id' => $new->id, 'actor_type' => 'operator']);
    }

    public function test_first_admin_link_and_code_appear_once(): void
    {
        $this->staff('berta', 'Berta Beispiel', $this->schuleB);
        $berta = Account::query()->where('subject', 'berta')->sole();
        $this->operator($this->anna);
        $url = "/portal/betrieb/schulen/{$this->schuleB->id}/erste-admin-person";
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('request', null)->where('members.0.label', 'Berta Beispiel'));
        $this->post($url, ['action' => 'code', 'channel' => 'phone'])->assertSessionHas('error');
        $link = $this->post($url, ['action' => 'create', 'account_id' => $berta->id, 'function' => 'Präsidium der Schulpflege', 'channel' => 'mail', 'order' => 'A-3'])->assertOk()->inertiaProps('issued');
        $this->assertSame('link', $link['kind']);
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('issued', null)->where('request.person', 'Berta Beispiel'));
        $this->post($url, ['action' => 'code', 'channel' => 'mail'])->assertSessionHas('error');
        $code = $this->post($url, ['action' => 'code', 'channel' => 'phone'])->assertOk()->inertiaProps('issued');
        $this->assertSame('code', $code['kind']);
        $this->post($url, ['action' => 'withdraw'])->assertSessionHas('success');
        $this->assertDatabaseHas('security_events', ['action' => 'ident.first_admin.members_viewed', 'organization_id' => $this->schuleB->id]);
        $this->page("/portal/betrieb/schulen/{$this->schuleA->id}/erste-admin-person", 'operator/first-admin', fn (AssertableInertia $p) => $p->where('members', []));
        Membership::query()->create(['account_id' => $this->anna->id, 'organization_id' => $this->schuleB->id, 'status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'manual']);
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->has('members', 1));
        $this->post($url, ['action' => 'create', 'account_id' => $this->anna->id, 'function' => 'Präsidium der Schulpflege', 'channel' => 'mail', 'order' => 'A-4'])->assertSessionHas('error');
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('request', null));
    }

    public function test_module_release_with_new_platform_rights_needs_two_operators(): void
    {
        $this->operators("op-a:{$this->anna->id},op-b:{$this->beat->id}");
        $access = self::access();
        $access['roles']['reader'][] = 'terms.export_sensitive';
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        app(AccessRegister::class)->record($this->glossary);
        $this->login('anna');
        $this->page('/portal/betrieb/module', 'operator/modules', fn (AssertableInertia $p) => $p->where('modules.0.waiting', 1));
        $pending = $this->page('/portal/betrieb/module/glossary', 'operator/module')->inertiaProps('pending');
        $this->assertSame(['Besonders schützenswerte Begriffe exportieren'], $pending[0]['changes'][0]['gained']);
        $this->travel(2)->seconds();
        $this->post('/portal/betrieb/module/glossary/berechtigungen/approve', ['fingerprint' => $pending[0]['fingerprint']])->assertSessionHasErrors('order');
        $this->post('/portal/betrieb/module/glossary/berechtigungen/approve', ['fingerprint' => $pending[0]['fingerprint'], 'order' => 'A-4'])->assertSessionHas('success');
        $this->assertSame($pending[0]['fingerprint'], app(AccessRegister::class)->current($this->glossary)?->fingerprint);
        $this->post('/portal/betrieb/module/glossary/zustand', ['active' => false])->assertSessionHas('success');
        $this->assertFalse($this->glossary->refresh()->active);
    }

    public function test_platform_roles_need_two_operators(): void
    {
        $this->hybridManifest();
        $this->operators("op-a:{$this->anna->id},op-b:{$this->beat->id}");
        $carla = $this->staff('carla', 'Carla Beispiel');
        $this->login('anna');
        $this->page('/portal/betrieb/plattformrollen', 'operator/platform', fn (AssertableInertia $p) => $p->where('modules.0.roles.0.key', 'platform_admin'));
        $data = ['module' => 'glossary', 'role' => 'platform_admin', 'account' => 'carla@schule.example', 'until' => now()->addMonths(5)->toDateString(), 'order' => 'A-5'];
        $this->post('/portal/betrieb/plattformrollen', [...$data, 'account' => 'niemand@schule.example'])->assertSessionHas('error');
        $this->post('/portal/betrieb/plattformrollen', $data)->assertSessionHas('success');
        $assignment = PlatformAssignment::query()->sole();
        $this->assertSame([RoleAssignment::REQUESTED, $carla->id, 'op-a'], [$assignment->state, $assignment->account_id, $assignment->requested_operator]);
        $this->post("/portal/betrieb/plattformrollen/{$assignment->id}/approve", ['order' => 'A-5'])->assertSessionHas('error');
        $this->flushSession();
        $this->login('beat');
        $this->post("/portal/betrieb/plattformrollen/{$assignment->id}/approve", ['order' => 'A-5'])->assertSessionHas('success');
        $this->post("/portal/betrieb/plattformrollen/{$assignment->id}/suspend", ['order' => 'A-6'])->assertSessionHas('success');
        $this->assertSame(RoleAssignment::SUSPENDED, $assignment->refresh()->state);
        $this->page('/portal/betrieb/plattformrollen', 'operator/platform', fn (AssertableInertia $p) => $p->has('assignments', 1));
        $this->travel(7)->months();   // abgelaufen
        $this->flushSession();
        $this->login('beat');
        $this->page('/portal/betrieb/plattformrollen', 'operator/platform', fn (AssertableInertia $p) => $p->has('assignments', 0));
    }

    public function test_account_lookup_needs_the_exact_address(): void
    {
        $this->operator($this->anna);
        $this->page('/portal/betrieb/konten', 'operator/accounts', fn (AssertableInertia $p) => $p->has('found', 1)->where('found.0.id', $this->beat->id)->where('found.0.memberships.0.organization', 'Schule Rollen A'), ['konto' => 'beat@schule.example']);
        $this->page('/portal/betrieb/konten', 'operator/accounts', fn (AssertableInertia $p) => $p->has('found', 1), ['konto' => $this->beat->id]);
        $this->page('/portal/betrieb/konten', 'operator/accounts', fn (AssertableInertia $p) => $p->has('found', 0), ['konto' => 'beat']);
        // in der Adresse gilt eine E-Mail-Adresse nicht: Sie stünde in Verlauf und Zugriffsprotokoll
        $this->page('/portal/betrieb/konten?konto=beat@schule.example', 'operator/accounts', fn (AssertableInertia $p) => $p->has('found', 0)->where('search', ''));
        $this->assertTrue($this->audited('ident.portal.account.viewed'));
    }

    public function test_imprint_comes_from_the_settings(): void
    {
        $this->page('/portal/info/impressum', 'info', fn (AssertableInertia $p) => $p->where('page.sections.0.text.0', 'Die Angaben zur Betreiberin sind noch nicht erfasst.'));
        $this->operator($this->anna);
        $this->page('/portal/betrieb/angaben', 'operator/settings', fn (AssertableInertia $p) => $p->has('fields', 5));
        $this->post('/portal/betrieb/angaben', ['privacy_url' => 'http://unsicher.example'])->assertSessionHas('error');
        $this->post('/portal/betrieb/angaben', ['operator_contact' => 'keine Adresse'])->assertSessionHas('error');
        $this->post('/portal/betrieb/angaben', ['operator_name' => 'Verein Beispiel', 'operator_contact' => 'kontakt@betrieb.example'])->assertSessionHas('success');
        $this->page('/portal/info/impressum', 'info', fn (AssertableInertia $p) => $p->where('page.sections.0.text', ['Verein Beispiel', 'kontakt@betrieb.example']));
    }

    public function test_information_pages_need_no_login(): void
    {
        foreach (array_keys(InfoPages::PAGES) as $page) {
            $this->page("/portal/info/{$page}", 'info', fn (AssertableInertia $p) => $p->has('page.title')->has('page.sections.0.title')->has('footer.groups', 3));
        }
        $this->get('/portal/info/gibt-es-nicht')->assertNotFound();
    }

    public function test_every_page_is_in_the_sitemap(): void
    {
        $this->assertSame([], PortalSitemap::missing());
        $areas = fn (): array => array_column($this->page('/portal/seiten', 'sitemap')->inertiaProps('groups'), 'area');
        $this->assertSame(['public'], $areas());
        $this->operators("op-a:{$this->anna->id}");
        $this->signIn($this->anna);
        $this->assertSame(['person', 'school', 'operator', 'public'], $areas());
        foreach ($this->get('/portal/seiten')->inertiaProps('groups') as $group) {
            foreach ($group['pages'] as $page) {
                $this->get($page['href'])->assertOk();
            }
        }
    }

    private function operator(Account $account): void
    {
        $this->operators("op-a:{$account->id}");
        $this->flushSession();
        $this->login((string) $account->subject)->assertRedirect(route('portal.home'));
    }
}
