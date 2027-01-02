<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\AccountAccess;
use App\Access\FirstAdmin;
use App\Access\RoleAssignments;
use App\Accounts\UnlinkedAccounts;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\FirstAdminRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\PlatformAssignment;
use App\Models\PortalOperator;
use App\Models\RoleAssignment;
use App\Portal\InfoPages;
use App\Portal\OperatorAccess;
use App\Portal\PortalOperators;
use App\Portal\PortalSitemap;
use EduKSX\Core\Fetch\SafeFetch;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Betreiberbereich (#188), Pflichtseiten und Sitemap (#190). */
class PortalOperatorTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    public function test_operators_of_the_server(): void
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

    public function test_operator_access_needs_a_second_operator(): void
    {
        $url = '/portal/betrieb/betreiberpersonen';
        $carla = $this->staff('carla', 'Carla Beispiel');
        $data = ['account' => 'carla@schule.example', 'code' => 'op-c', 'order' => 'A-8'];
        $this->operator($this->anna);
        $this->page($url, 'operator/people', fn (AssertableInertia $p) => $p->has('people', 1)->where('people.0.state', 'server')->where('second', false));
        $this->post($url, $data)->assertSessionHas('error');   // allein geht nichts

        $this->operators("op-a:{$this->anna->id},op-b:{$this->beat->id}");
        foreach ([['code' => 'OP-B'], ['code' => 'portal'], ['code' => 'x y'], ['account' => $this->anna->id], ['account' => $this->beat->id]] as $wrong) {
            $this->post($url, [...$data, ...$wrong])->assertSessionHas('error');
        }
        $this->post($url, [...$data, 'order' => ''])->assertSessionHasErrors('order');
        $this->post($url, $data)->assertSessionHas('success');
        $this->post($url, $data)->assertSessionHas('error');
        $entry = PortalOperator::query()->sole();
        $this->assertNull(PortalOperators::code($carla), 'ein Antrag gibt noch nichts');
        $this->post("{$url}/{$entry->id}/approve", ['order' => 'A-8'])->assertSessionHas('error');

        $this->flushSession();
        $this->login('beat');
        $this->page('/portal/betrieb', 'operator/overview', fn (AssertableInertia $p) => $p->where('counts.operator_requests', 1));
        $this->page($url, 'operator/people', fn (AssertableInertia $p) => $p->where('people.2.traits', "carla@schule.example, Konto bei Ident, {$carla->id}, Auftrag A-8"));
        $this->post("{$url}/{$entry->id}/approve", ['order' => 'A-8'])->assertSessionHas('success');
        $this->assertSame('op-c', PortalOperators::code($carla));
        $this->flushSession();
        $this->login('carla');
        $this->page($url, 'operator/people', fn (AssertableInertia $p) => $p->has('people', 3)->where('people.2.by', 'op-a und op-b')->where('people.2.self', true));

        // Der Server geht vor: gleiches Kürzel oder gleiches Konto dort
        $this->operators("op-a:{$this->anna->id},op-c:{$this->beat->id}");
        $this->assertNull(PortalOperators::code($carla));
        $this->operators("op-a:{$this->anna->id},op-b:{$this->beat->id}");

        $this->post("{$url}/{$entry->id}/revoke", ['order' => 'A-9'])->assertRedirect(route('portal.home'));
        $this->get($url)->assertForbidden();
        foreach (['requested', 'approved', 'revoked'] as $step) {
            $this->assertDatabaseHas('security_events', ['action' => "ident.operator_access.{$step}", 'actor_type' => 'operator']);
        }
        // das Kürzel bleibt der Person, damit das Protokoll eindeutig ist
        $dora = $this->staff('dora', 'Dora Beispiel');
        $this->flushSession();
        $this->login('anna');
        $this->post($url, [...$data, 'account' => $dora->id])->assertSessionHas('error');
        $this->post($url, $data)->assertSessionHas('success');
    }

    public function test_operator_access_checks_again_when_approving(): void
    {
        $access = app(OperatorAccess::class);
        $carla = $this->staff('carla', 'Carla Beispiel');
        $both = "op-a:{$this->anna->id},op-b:{$this->beat->id}";
        $this->operators($both);
        $refused = function (callable $step, string $text): void {
            try {
                $step();
                $this->fail("Erwartet: {$text}");
            } catch (ProblemException $e) {
                $this->assertStringContainsString($text, $e->getMessage());
            }
        };
        $entry = $access->request($carla, 'op-c', 'A-1', $this->anna, 'op-a');
        $approve = fn () => $access->approve($entry, $this->beat, 'op-b');
        $this->operators("op-x:{$this->beat->id},op-b:{$carla->id}");
        $refused($approve, 'gehört nicht mehr zum Betrieb');
        $this->operators($both);
        DB::table('account_locks')->insert(['account_id' => $carla->id, 'cause' => 'deactivated', 'created_at' => now()]);
        $refused($approve, 'gesperrt');
        DB::table('account_locks')->delete();
        $this->travel(15)->days();
        $refused($approve, 'älter als');
        $this->assertDatabaseMissing('security_events', ['action' => 'ident.operator_access.expired']);
        $new = $access->request($carla, 'op-c', 'A-2', $this->anna, 'op-a');   // der verfallene macht Platz
        $this->assertSame(PortalOperator::REJECTED, $entry->refresh()->state);
        $this->assertDatabaseHas('security_events', ['action' => 'ident.operator_access.expired']);
        $access->approve($new, $this->beat, 'op-b');

        // Aufräumen löscht weder das Konto einer Betreiberperson noch einen geltenden Zugang
        Membership::query()->where('account_id', $carla->id)->delete();
        $carla->forceFill(['unassigned_since' => now()->subYear()])->save();
        app(UnlinkedAccounts::class)->pruneUnassigned();
        $this->assertModelExists($carla);
        $this->travel(6)->years();
        $this->assertSame(1, OperatorAccess::purge());
        $this->assertModelExists($new);
    }

    public function test_link_and_code_come_from_two_operators(): void
    {
        $berta = $this->staff('berta', 'Berta Beispiel', $this->schuleB);
        $url = "/portal/betrieb/schulen/{$this->schuleB->id}/erste-admin-person";
        $this->operators("op-a:{$this->anna->id},op-b:{$this->beat->id}");
        $this->login('anna');
        $this->post($url, ['action' => 'create', 'account_id' => $berta->id, 'function' => 'Präsidium der Schulpflege', 'channel' => 'mail', 'order' => 'A-3'])->assertOk();
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('request.code_by_other', true)->where('request.own_link', true));
        $this->post($url, ['action' => 'code', 'channel' => 'phone'])->assertSessionHas('error');
        $request = FirstAdminRequest::query()->sole();
        $this->artisan('ident:first-admin', ['action' => 'code', 'request' => $request->id, '--channel' => 'phone', '--operator' => 'OP-A'])->expectsOutputToContain('andere Betreiberperson')->assertFailed();
        // zählt nur, wer nicht selbst vorgesehen ist: sonst gäbe es niemanden für den Code
        $this->operators("op-a:{$this->anna->id},op-b:{$berta->id}");
        $this->assertFalse(FirstAdmin::codeByOther($request));
        $this->artisan('ident:first-admin', ['action' => 'code', 'request' => $request->id, '--channel' => 'phone', '--operator' => 'op-b'])->expectsOutputToContain('eigenes Konto')->assertFailed();
        // eine Person entzieht der anderen den Zugang und will danach beides ausstellen
        $this->operators("op-a:{$this->anna->id}");
        $this->assertFalse(FirstAdmin::codeByOther($request));
        $other = PortalOperator::query()->create(['account_id' => $this->beat->id, 'code' => 'op-b', 'state' => PortalOperator::ACTIVE, 'requested_operator' => 'op-a', 'order_reference' => 'A-1']);
        app(OperatorAccess::class)->revoke($other);
        $this->assertTrue(FirstAdmin::codeByOther($request));
        $other->delete();
        // ein gesperrtes Konto kann nicht einspringen
        $this->operators("op-a:{$this->anna->id},op-b:{$this->beat->id}");
        DB::table('account_locks')->insert(['account_id' => $this->beat->id, 'cause' => 'locked', 'created_at' => now()]);
        $this->assertFalse(FirstAdmin::codeByOther($request));
        DB::table('account_locks')->delete();
        $this->flushSession();
        $this->login('beat');
        $this->assertSame('code', $this->post($url, ['action' => 'code', 'channel' => 'phone'])->assertOk()->inertiaProps('issued.kind'));
    }

    public function test_module_is_prepared_without_a_key(): void
    {
        Http::fake(['https://co*.example/*' => Http::response(['manifest_version' => '1', 'module' => 'codex', 'name' => 'EduKSX-Codex', 'version' => '1.0.0', 'operation_mode' => 'central', 'api_versions' => ['v1'],
            'standards' => ['db' => '1.2.1', 'api' => '1.1.1'], 'roles' => ['reader'], 'events_consumed' => [], 'urls' => ['up' => '/up', 'health' => '/health']])]);
        SafeFetch::resolveUsing(fn (string $host) => [$host === 'intern.example' ? '10.0.0.5' : '93.184.216.34']);
        $this->operator($this->anna);
        $this->page('/portal/betrieb/module', 'operator/modules', fn (AssertableInertia $p) => $p->where('free', fn ($free) => $free->contains('codex') && ! $free->contains('glossary')));
        $this->post('/portal/betrieb/module', ['module' => 'codex', 'url' => 'kaputt'])->assertSessionHasErrors('url');
        foreach ([['glossary', 'https://codex.example'], ['fremd', 'https://codex.example'], ['codex', 'https://intern.example']] as [$module, $url]) {
            $this->post('/portal/betrieb/module', ['module' => $module, 'url' => $url])->assertSessionHas('error', fn (string $text): bool => ! str_contains($text, 'EDUKSX_'));
        }
        $this->post('/portal/betrieb/module', ['module' => 'codex', 'url' => 'https://codex.example'])->assertRedirect(route('portal.operator.module', 'codex'));
        $codex = ConnectedModule::findByKey('codex');
        $this->assertSame([false, true], [$codex?->active, $codex?->key_pending]);
        $this->post('/portal/betrieb/module', ['module' => 'codex', 'url' => 'https://codex-neu.example'])->assertSessionHas('success');   // Adresse berichtigen
        $this->assertSame('https://codex-neu.example', $codex?->refresh()->base_url);
        $hidden = $codex->signing_key;
        $this->assertStringNotContainsString((string) $hidden, (string) $this->page('/portal/betrieb/module/codex', 'operator/module', fn (AssertableInertia $p) => $p->where('module.key_pending', true))->getContent());
        $this->post('/portal/betrieb/module/codex/zustand', ['active' => true])->assertSessionHas('error');
        $this->artisan('ident:module', ['action' => 'rotate-key', 'module' => 'codex', '--operator' => 'op-a'])->assertFailed();
        $this->artisan('ident:module', ['action' => 'issue-key', 'module' => 'codex', '--operator' => 'op-a'])->expectsConfirmation('Gehört diese Adresse zum Modul?')->assertFailed();
        $this->artisan('ident:module', ['action' => 'issue-key', 'module' => 'codex', '--operator' => 'op-a'])->expectsConfirmation('Gehört diese Adresse zum Modul?', 'yes')->expectsOutputToContain('Signaturschlüssel')->assertSuccessful();
        $this->assertNotSame($hidden, $codex?->refresh()->signing_key);
        $this->artisan('ident:module', ['action' => 'issue-key', 'module' => 'codex', '--operator' => 'op-a'])->assertFailed();
        $this->post('/portal/betrieb/module/codex/zustand', ['active' => true])->assertSessionHas('success');
        $this->post('/portal/betrieb/module', ['module' => 'codex', 'url' => 'https://codex.example'])->assertSessionHas('error');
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

    public function test_operator_invites_and_confirms_the_first_person(): void
    {
        $this->operator($this->anna);
        $url = "/portal/betrieb/schulen/{$this->schuleB->id}/erste-admin-person";
        $invite = ['action' => 'invite', 'email' => 'erste@schule.example', 'order' => 'A-7'];
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('enabled', false));
        $this->post($url, $invite)->assertSessionHas('error');
        $early = Membership::query()->create(['account_id' => $this->beat->id, 'organization_id' => $this->schuleB->id, 'status' => Membership::PROPOSED, 'org_role' => 'member', 'source' => 'edulog']);
        $this->post($url, ['action' => 'confirm', 'membership_id' => $early->id, 'order' => 'A-7'])->assertSessionHas('error');
        $early->delete();
        $this->schuleB->update(['portal_enabled_at' => now(), 'privacy_notice_url' => 'https://b.example/ds', 'privacy_notice_version' => '1']);
        $this->post($url, [...$invite, 'email' => 'kaputt'])->assertSessionHasErrors('email');
        $old = $this->post($url, [...$invite, 'email' => 'falsch@schule.example'])->assertOk()->inertiaProps('issued.value');
        $link = $this->post($url, $invite)->assertOk()->inertiaProps('issued');
        $this->assertSame('invitation', $link['kind']);
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('issued', null)->where('invitation.email', 'erste@schule.example')->where('proposals', []));
        // eine Schule mit Admin-Person lädt selbst ein
        $this->post("/portal/betrieb/schulen/{$this->schuleA->id}/erste-admin-person", $invite)->assertSessionHas('error');

        $this->flushSession();
        $this->post('/portal/einladung', ['token' => explode('#', $old)[1]])->assertSessionHas('error');
        $this->post('/portal/einladung', ['token' => explode('#', $link['value'])[1]]);
        $this->ident->extraClaims = ['name' => 'Eva Erste', 'email' => 'erste@schule.example', 'email_verified' => true];
        $this->login('eva')->assertRedirect(route('portal.invitation'));
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '1'])->assertSessionHas('success');
        $membership = Membership::query()->where('organization_id', $this->schuleB->id)->sole();
        $this->assertSame(Membership::PROPOSED, $membership->status);

        $this->ident->extraClaims = [];
        $this->operator($this->anna);
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('invitation', null)->where('proposals.0.person', 'Eva Erste')->where('proposals.0.traits', 'erste@schule.example, Anmeldung mit Konto bei Ident'));
        $confirm = ['action' => 'confirm', 'membership_id' => $membership->id, 'order' => 'A-7'];
        $this->post("/portal/betrieb/schulen/{$this->schuleA->id}/erste-admin-person", $confirm)->assertSessionHas('error');
        $this->post($url, $confirm)->assertSessionHas('success');
        $this->assertSame([Membership::CONFIRMED, 'member'], [$membership->refresh()->status, $membership->org_role]);
        $this->post($url, $confirm)->assertSessionHas('error');
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('members.0.label', 'Eva Erste')->where('proposals', []));
        foreach (['first_admin.invited', 'first_admin.member_confirmed'] as $action) {
            $this->assertDatabaseHas('security_events', ['action' => "ident.{$action}", 'organization_id' => $this->schuleB->id, 'actor_type' => 'operator']);
        }
    }

    public function test_operator_cannot_confirm_the_own_membership_and_withdraws_an_invitation(): void
    {
        $this->operator($this->anna);
        $url = "/portal/betrieb/schulen/{$this->schuleB->id}/erste-admin-person";
        $this->schuleB->update(['portal_enabled_at' => now(), 'privacy_notice_url' => 'https://b.example/ds', 'privacy_notice_version' => '1']);
        $own = Membership::query()->create(['account_id' => $this->anna->id, 'organization_id' => $this->schuleB->id, 'status' => Membership::PROPOSED, 'org_role' => 'admin', 'source' => 'edulog']);
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('proposals', []));
        $this->post($url, ['action' => 'confirm', 'membership_id' => $own->id, 'order' => 'A-8'])->assertSessionHas('error');
        $this->assertSame(Membership::PROPOSED, $own->refresh()->status);
        $this->post($url, ['action' => 'invite', 'email' => 'erste@schule.example', 'order' => 'A-8'])->assertOk();
        $this->post($url, ['action' => 'uninvite'])->assertSessionHas('success');
        $this->post($url, ['action' => 'uninvite'])->assertSessionHas('error');
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('invitation', null));
    }

    public function test_account_of_an_operator_without_edulog(): void
    {
        $this->artisan('ident:accounts', ['action' => 'add', '--subject' => 'olga@schule.example', '--operator' => 'op-a'])->assertFailed();
        $this->artisan('ident:accounts', ['action' => 'add', '--subject' => 'olga', '--operator' => 'op-a'])->assertSuccessful();
        $this->artisan('ident:accounts', ['action' => 'add', '--subject' => 'olga', '--operator' => 'op-a'])->assertSuccessful();
        $olga = Account::query()->where('subject', 'olga')->sole();
        $this->operator($olga);
        $this->get('/portal/betrieb')->assertOk();
        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();
        $this->assertModelExists($olga);
    }

    public function test_the_school_confirms_the_second_admin_when_nobody_else_can(): void
    {
        $carla = $this->staff('carla', 'Carla Beispiel', $this->schuleB);
        $doris = $this->staff('doris', 'Doris Muster', $this->schuleB);
        $this->install($carla, 'org_admin', $this->schuleB);
        $this->schuleB->update(['portal_enabled_at' => now(), 'privacy_notice_url' => 'https://schule-b.example/datenschutz', 'privacy_notice_version' => '2026-12']);
        $this->signIn($carla, $this->schuleB);
        $person = Membership::query()->where('account_id', $doris->id)->sole()->id;
        $this->post("/portal/schule/personen/{$person}/rollen", ['role' => 'org_admin'])->assertSessionHas('success');
        $assignment = RoleAssignment::query()->where('account_id', $doris->id)->sole();
        $this->assertSame(RoleAssignment::REQUESTED, $assignment->state);
        $this->page('/portal/schule/antraege', 'school/requests', fn (AssertableInertia $p) => $p->where('requests.0.blocked', 'nobody'));

        $this->flushSession();
        $this->operator($this->anna);
        $url = "/portal/betrieb/schulen/{$this->schuleB->id}/erste-admin-person";
        $this->page($url, 'operator/first-admin', fn (AssertableInertia $p) => $p->where('members', [])->where('waiting.0.person', 'Doris Muster')->where('waiting.0.requested_by', 'Carla Beispiel'));
        $data = ['action' => 'create', 'account_id' => $doris->id, 'assignment_id' => $assignment->id, 'function' => 'Schulpräsidium', 'channel' => 'mail', 'order' => 'B-1'];
        $this->post($url, [...$data, 'assignment_id' => null])->assertSessionHas('error');   // Erstbesetzung gibt es hier nicht
        $this->post("/portal/betrieb/schulen/{$this->schuleA->id}/erste-admin-person", $data)->assertSessionHas('error');
        $link = $this->post($url, $data)->assertOk()->inertiaProps('issued')['value'];
        $code = $this->post($url, ['action' => 'code', 'channel' => 'phone'])->assertOk()->inertiaProps('issued')['value'];
        $this->flushSession();
        $page = $this->post('/bestaetigung', ['key' => explode('#', $link)[1], 'code' => $code])->assertOk()->assertSee('Doris Muster')->assertSee('Carla Beispiel')->assertSee('doris@schule.example')->assertSee('ab sofort, unbefristet');
        $this->assertSame(1, preg_match('/name="ticket" value="([^"]+)"/', (string) $page->getContent(), $m));
        $this->post('/bestaetigung/entscheid', ['ticket' => html_entity_decode($m[1] ?? ''), 'decision' => 'confirm', 'independent' => '1'])->assertOk();
        $assignment->refresh();
        $this->assertSame([RoleAssignment::ACTIVE, null, 'bestaetigende-stelle', 'B-1'], [$assignment->state, $assignment->approved_by, $assignment->operator, $assignment->order_reference]);
        $this->assertDatabaseHas('security_events', ['action' => 'ident.first_admin.confirmed', 'organization_id' => $this->schuleB->id, 'actor_type' => 'guest']);
        app(Memberships::class)->reconcileOrgRoles();
        $this->assertSame('admin', Membership::query()->find($person)?->org_role);
        $this->signIn($carla, $this->schuleB);
        $this->page("/portal/schule/personen/{$person}", 'school/person', fn (AssertableInertia $p) => $p->where('assignments.0.approved_by', 'der vorgesetzten Stelle'));
    }

    public function test_the_body_does_not_replace_an_approver_of_the_school(): void
    {
        $doris = $this->staff('doris', 'Doris Muster', $this->schuleA);
        $request = fn (): RoleAssignment => app(RoleAssignments::class)->request($this->schuleA, $doris, 'org_admin', ['organization' => (string) $this->schuleA->id],
            now()->toDateTimeImmutable(), null, null, $this->anna, 'SCH-1', 'portal', true);
        $assignment = $request();
        $first = app(FirstAdmin::class);
        try {
            $first->createFor($assignment, 'Schulpräsidium', 'mail', 'B-1', 'op-a');
            $this->fail('Beat kann genehmigen');
        } catch (ProblemException $e) {
            $this->assertStringContainsString('andere Person', $e->getMessage());
        }
        // Beat fällt aus: jetzt darf die vorgesetzte Stelle; lehnt sie ab, ist auch der Antrag erledigt
        RoleAssignment::query()->where('account_id', $this->beat->id)->update(['state' => RoleAssignment::SUSPENDED]);
        $body = $first->createFor($assignment, 'Schulpräsidium', 'mail', 'B-1', 'op-a')['request'];
        $first->decide($body, false);
        $this->assertSame(RoleAssignment::REJECTED, $assignment->refresh()->state);
        // zieht die Schule den Antrag zurück, gilt der Link nicht mehr und blockiert keinen neuen
        $second = $request();
        $body = $first->createFor($second, 'Schulpräsidium', 'mail', 'B-2', 'op-a')['request'];
        app(RoleAssignments::class)->reject($second, 'x', 'portal');
        $this->assertFalse(FirstAdminRequest::pending()->exists());
        $first->createFor($request(), 'Schulpräsidium', 'mail', 'B-3', 'op-a');
        $this->assertSame(FirstAdminRequest::EXPIRED, $body->refresh()->state);
    }

    public function test_the_body_confirms_only_requests_that_still_count(): void
    {
        $doris = $this->staff('doris', 'Doris Muster', $this->schuleA);
        RoleAssignment::query()->where('account_id', $this->beat->id)->update(['state' => RoleAssignment::SUSPENDED]);
        $assignments = app(RoleAssignments::class);
        $assignment = $assignments->request($this->schuleA, $doris, 'org_admin', ['organization' => (string) $this->schuleA->id],
            now()->toDateTimeImmutable(), now()->addDays(5)->toDateTimeImmutable(), null, $this->anna, 'SCH-1', 'portal', true);
        $this->assertTrue($assignments->needsBody($assignment));
        $this->assertFalse($assignments->bodyInvolved($assignment));
        $this->install($doris, 'board.president');
        $this->assertTrue($assignments->bodyInvolved($assignment), 'das Präsidium bestätigt sich nicht selbst');

        // niemand vom Betrieb bringt den eigenen Antrag voran, auch nicht auf der Befehlszeile
        $this->operators("op-a:{$this->anna->id}");
        $create = fn (string $operator) => $this->artisan('ident:first-admin', ['action' => 'create', '--assignment' => $assignment->id, '--function' => 'Schulpflege', '--channel' => 'mail', '--order' => 'B-1', '--operator' => $operator]);
        $create('op-a')->expectsOutputToContain('eigenes Konto')->assertFailed();
        // genehmigen auf der Befehlszeile darf nur, wer es an der Schule darf
        $other = $this->staff('emil', 'Emil Mitglied', $this->schuleA);
        $this->artisan('ident:assign', ['action' => 'approve', 'assignment' => $assignment->id, '--approved-by' => $other->id, '--order' => 'B-1', '--operator' => 'op-b'])->expectsOutputToContain('nicht genehmigen')->assertFailed();

        // das Konto der beantragenden Person wird gesperrt: Der Betreiberbereich zeigt den Weg zur Erstbesetzung
        app(AccountAccess::class)->lock($this->anna, 'deactivated');
        $this->assertFalse($assignments->needsBody($assignment));
        $olga = $this->staff('olga', 'Olga Betrieb', $this->schuleB);
        $this->operator($olga);
        $this->page("/portal/betrieb/schulen/{$this->schuleA->id}/erste-admin-person", 'operator/first-admin', fn (AssertableInertia $p) => $p->where('organization.admins', 0)->where('waiting', [])->has('members'));
        app(AccountAccess::class)->unlock($this->anna, 'deactivated');
        $this->travel(6)->days();
        $this->assertFalse($assignments->needsBody($assignment), 'letzter Tag vorbei');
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
        $version = trim((string) file_get_contents(base_path('VERSION')));
        $this->page('/portal/info/hilfe', 'info', fn (AssertableInertia $p) => $p->where('footer.source', InfoPages::REPOSITORY."/tree/v{$version}")->where('modules', []));
        $this->get('/portal/info/gibt-es-nicht')->assertNotFound();
    }

    public function test_every_page_is_in_the_sitemap(): void
    {
        $this->assertSame([], PortalSitemap::missing());
        $areas = fn (): array => array_column($this->page('/portal/sitemap', 'sitemap')->inertiaProps('groups'), 'area');
        $this->assertSame(['public'], $areas());
        $this->operators("op-a:{$this->anna->id}");
        $this->signIn($this->anna);
        $this->assertSame(['person', 'school', 'operator', 'public'], $areas());
        foreach ($this->get('/portal/sitemap')->inertiaProps('groups') as $group) {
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
