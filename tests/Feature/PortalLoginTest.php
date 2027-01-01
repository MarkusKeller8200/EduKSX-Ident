<?php

namespace Tests\Feature;

use App\Models\RoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Anmeldung, Sitzung und Zugang zum Portal (#150, VS3–VS6, VS16). */
class PortalLoginTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    public function test_disabled_portal_does_not_exist(): void
    {
        config(['ident.portal.enabled' => false]);

        $this->get('/portal')->assertNotFound();
        $this->get('/portal/anmelden')->assertNotFound();
        $this->post('/portal/schule/einladungen')->assertNotFound();
    }

    public function test_session_and_cookies_exist_only_below_portal(): void
    {
        $this->assertSame([], $this->get('/')->assertOk()->headers->getCookies());
        $cookies = $this->get('/portal/anmelden')->assertOk()->headers->getCookies();
        $this->assertEqualsCanonicalizing(['ident_portal', 'XSRF-TOKEN'], array_map(fn ($c) => $c->getName(), $cookies));
        foreach ($cookies as $cookie) {
            $this->assertSame('/portal', $cookie->getPath());
        }
    }

    public function test_pages_need_a_login_and_are_never_cached(): void
    {
        $this->get('/portal')->assertRedirect(route('portal.login'));
        $this->get('/portal/schule/personen')->assertRedirect(route('portal.login'));
        $this->get('/portal/betrieb')->assertRedirect(route('portal.login'));
        $response = $this->page('/portal/anmelden', 'login', fn (AssertableInertia $p) => $p->where('configured', true)->where('auth', null)->where('school', null));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
    }

    public function test_login_with_passkey_opens_the_school(): void
    {
        $this->login('anna')->assertRedirect(route('portal.home'));
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->where('auth.name', 'Anna Admin')->where('auth.passkey', true)->where('auth.operator', false)
            ->has('memberships', 1)->where('memberships.0.organization', 'Schule Rollen A')->where('memberships.0.manages', true)->where('memberships.0.enabled', true));
        $this->get('/portal/schule')->assertRedirect(route('portal.home'));
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id])->assertRedirect(route('portal.school'));
        $this->page('/portal/schule', 'school/overview', fn (AssertableInertia $p) => $p->where('school.name', 'Schule Rollen A')->where('counts.members', 2)->where('admins', 2));
        $this->assertTrue($this->audited('ident.portal.login'));
        $this->assertTrue($this->audited('ident.portal.entered'));
    }

    public function test_administration_refuses_a_login_without_passkey(): void
    {
        $this->login('anna', passkey: false)->assertRedirect(route('portal.home'));
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->where('auth.passkey', false)->where('auth.freshUntil', null));
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id])->assertSessionHas('error');
        $this->get('/portal/schule')->assertRedirect(route('portal.home'));
    }

    public function test_the_menu_follows_the_rights(): void
    {
        $paths = fn (string $url, string $component): array => collect($this->page($url, $component)->inertiaProps('nav'))->flatMap(fn (array $area) => array_column($area['pages'], 'href'))->all();
        $this->assertSame([], preg_grep('#^/portal/(schule|betrieb)#', $paths('/portal/anmelden', 'login')));
        $this->login('anna', passkey: false);
        $this->assertSame([], preg_grep('#^/portal/(schule|betrieb)#', $paths('/portal', 'home')));
        $this->signIn($this->anna);
        $menu = $paths('/portal/schule', 'school/overview');
        $this->assertContains('/portal/schule/personen', $menu);
        $this->assertNotContains('/portal/schule/protokoll', $menu);
        $this->assertSame([], preg_grep('#^/portal/betrieb#', $menu));
    }

    public function test_error_pages_stay_in_the_portal_and_name_no_address(): void
    {
        $this->signIn($this->anna);
        foreach (['/portal/gibt-es-nicht' => 404, '/portal/schule/protokoll' => 403] as $url => $status) {
            $response = $this->get($url)->assertStatus($status)->assertInertia(fn (AssertableInertia $p) => $p->component('error', false)->where('status', $status));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $this->getJson('/portal/gibt-es-nicht')->assertNotFound()->assertHeaderMissing('X-Inertia');
        $this->assertStringNotContainsString('data-page', (string) $this->get('/gibt-es-nicht')->assertNotFound()->getContent());
    }

    public function test_unknown_and_locked_accounts_get_the_same_answer(): void
    {
        $this->login('nobody')->assertRedirect(route('portal.login'));
        $message = session('error');
        DB::table('account_locks')->insert(['account_id' => $this->anna->id, 'cause' => 'deactivated', 'created_at' => now()]);
        $this->login('anna')->assertRedirect(route('portal.login'))->assertSessionHas('error', $message);
        $this->assertNotNull($message);
        $this->assertTrue($this->audited('ident.portal.login_failed', 'denied'));
    }

    public function test_a_lock_and_lost_rights_end_the_access_at_once(): void
    {
        $this->signIn($this->anna);
        RoleAssignment::query()->where('account_id', $this->anna->id)->update(['state' => RoleAssignment::REVOKED]);
        $this->get('/portal/schule/personen')->assertRedirect(route('portal.home'));

        $this->signIn($this->beat);
        DB::table('account_locks')->insert(['account_id' => $this->beat->id, 'cause' => 'deactivated', 'created_at' => now()]);
        $this->get('/portal/schule/personen')->assertRedirect(route('portal.login'));
    }

    public function test_only_released_schools_and_own_schools(): void
    {
        $this->login('anna');
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleB->id])->assertSessionHas('error');
        $this->assertTrue($this->audited('ident.portal.refused', 'denied'));
        $this->schuleA->update(['portal_enabled_at' => null]);
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id])->assertSessionHas('error');
        $this->get('/portal/schule')->assertRedirect(route('portal.home'));
    }

    public function test_one_school_per_session(): void
    {
        $both = $this->staff('carla', 'Carla Beispiel', $this->schuleA, $this->schuleB);
        $this->install($both);
        $this->install($both, organization: $this->schuleB);
        $this->schuleB->update(['portal_enabled_at' => now()]);
        $this->signIn($both);
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleB->id])->assertSessionHas('error');
        $this->page('/portal/schule', 'school/overview', fn (AssertableInertia $p) => $p->where('school.name', 'Schule Rollen A'));
    }

    public function test_changes_need_a_fresh_confirmation(): void
    {
        $this->signIn($this->anna);
        $this->travel(11)->minutes();
        $this->page('/portal/schule', 'school/overview', fn (AssertableInertia $p) => $p->where('auth.freshUntil', null));
        $this->post('/portal/schule/einladungen', ['addresses' => ['neu@schule.example'], 'staff' => true])->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseCount('invitations', 0);

        $this->confirm('anna', ['user', 'mfa'], '/portal/schule/personen')->assertRedirect('/portal/schule/personen');
        $this->post('/portal/schule/einladungen', ['addresses' => ['neu@schule.example'], 'staff' => true])->assertOk();
        $this->assertDatabaseCount('invitations', 1);
    }

    public function test_confirmation_needs_the_same_account_and_a_passkey(): void
    {
        $this->signIn($this->anna);
        $this->travel(11)->minutes();
        $this->confirm('beat', ['user', 'mfa'])->assertSessionHas('error');
        $this->page('/portal/schule', 'school/overview', fn (AssertableInertia $p) => $p->where('auth.freshUntil', null)->where('auth.name', 'Anna Admin'));
        $this->confirm('anna', ['pwd', 'otp', 'mfa'])->assertSessionHas('error');
        $this->page('/portal/schule', 'school/overview', fn (AssertableInertia $p) => $p->where('auth.freshUntil', null));
    }

    public function test_return_address_stays_in_the_portal(): void
    {
        $this->signIn($this->anna);
        foreach (['https://boese.example', '//boese.example', '/portal/../api', '/api/v1'] as $bad) {
            $this->confirm('anna', ['user', 'mfa'], $bad)->assertRedirect(route('portal.home'));
        }
    }

    public function test_session_ends_after_the_maximum(): void
    {
        $this->signIn($this->anna);
        $this->travel(12 * 60 + 1)->minutes();
        $this->get('/portal/schule')->assertRedirect(route('portal.login'));
    }

    public function test_logout_ends_both_sessions(): void
    {
        $this->signIn($this->anna);
        $this->post('/portal/abmelden')->assertRedirect(route('portal.login'));
        $this->assertCount(1, $this->ident->endedSessions);
        $this->get('/portal')->assertRedirect(route('portal.login'));
    }

    public function test_callback_without_a_started_login_is_refused(): void
    {
        $this->get('/portal/anmelden/rueckkehr?code=x&state=y')->assertRedirect(route('portal.login'))->assertSessionHas('error');
        $this->assertTrue($this->audited('ident.portal.login_failed', 'failed'));
    }

    public function test_an_outage_names_the_office_of_the_school(): void
    {
        config(['app.locale' => 'en']);
        $outage = fn () => $this->get('/portal/anmelden/rueckkehr?error=temporarily_unavailable&state='.$this->startedState())->assertRedirect(route('portal.login'));
        $outage()->assertSessionHas('error', fn (string $text): bool => str_contains($text, 'zurzeit gestört') && str_contains($text, 'zuständige Stelle Ihrer Schule'));
        config(['eduksx.federation.support' => 'Informatik der Schule, Telefon 000']);
        $outage()->assertSessionHas('error', fn (string $text): bool => str_ends_with($text, 'Informatik der Schule, Telefon 000'));

        $this->get('/portal/anmelden/rueckkehr?error=access_denied&state='.$this->startedState())->assertSessionHas('error', 'Die Anmeldung wurde abgebrochen. Bitte nochmals versuchen.');
    }

    /** `state` einer begonnenen Anmeldung, wie ihn der Anbieter zurückgibt. */
    private function startedState(): string
    {
        parse_str((string) parse_url((string) $this->get('/portal/anmelden/start')->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return (string) $query['state'];
    }

    /** @param  list<string>  $amr */
    private function confirm(string $subject, array $amr, string $return = '/portal/schule')
    {
        $this->ident->subject = $subject;
        $this->ident->amr = $amr;
        $start = $this->get('/portal/bestaetigen?zurueck='.urlencode($return))->assertRedirect();

        return $this->get($this->ident->authorize((string) $start->headers->get('Location')));
    }
}
