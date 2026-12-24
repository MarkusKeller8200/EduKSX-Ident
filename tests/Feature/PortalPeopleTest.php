<?php

namespace Tests\Feature;

use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Personen, Rollen, Anträge und Überprüfung im Portal (#150, #151, VS6–VS11). */
class PortalPeopleTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    public function test_list_shows_only_the_own_school_without_addresses(): void
    {
        $this->staff('carla', 'Carla Beispiel', $this->schuleA);
        $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $this->signIn($this->anna);

        $response = $this->page('/portal/schule/personen', 'school/people', fn (AssertableInertia $p) => $p->has('people', 3)->where('pagination.total', 3)->where('people.0.name', 'Anna Admin')
            ->where('people.0.roles.0.label', 'Organisations-Admin'));
        $response->assertDontSee('Fritz Fremd')->assertDontSee('schule.example');
        $this->page('/portal/schule/personen', 'school/people', fn (AssertableInertia $p) => $p->has('people', 1)->where('people.0.name', 'Carla Beispiel'), ['suche' => 'carl']);
        $this->page('/portal/schule/personen', 'school/people', fn (AssertableInertia $p) => $p->has('people', 0), ['suche' => '%']);
        $this->page('/portal/schule/personen?rolle=org_admin', 'school/people', fn (AssertableInertia $p) => $p->has('people', 2));
    }

    public function test_module_switcher_shows_only_own_modules(): void
    {
        $this->connectModule('registry', ['reader']);
        $this->connectModule('codex', ['reader']);
        $this->membership($this->anna)->moduleRoles()->create(['module' => 'registry', 'role' => 'reader']);
        $this->moduleInstance('glossary-a', 'ident:access.state', $this->schuleA);
        $this->signIn($this->anna);
        $modules = fn (): array => $this->get('/portal/schule')->assertOk()->inertiaProps('modules');

        // glossary aus der Zuweisung (Version 2), registry aus der alten Rolle (Version 1), codex ohne Rolle nicht
        $this->assertSame(['glossary', 'registry'], array_column($modules(), 'key'));
        $this->assertSame(['key', 'name', 'url'], array_keys($modules()[0]), 'keine Rollen, kein fremdes Symbol');

        $this->glossary->update(['active' => false]);
        $this->assertSame(['registry'], array_column($modules(), 'key'));
    }

    public function test_other_schools_do_not_exist(): void
    {
        $other = $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $membership = $this->membership($other, $this->schuleB);
        $assignment = $this->install($other, 'pedagogy.teacher', $this->schuleB);
        $this->signIn($this->anna);

        $this->get("/portal/schule/personen/{$membership->id}")->assertNotFound();
        $this->post("/portal/schule/personen/{$membership->id}/entziehen")->assertNotFound();
        $this->post("/portal/schule/personen/{$membership->id}/rollen", ['role' => 'pedagogy.teacher'])->assertNotFound();
        $this->post("/portal/schule/zuweisungen/{$assignment->id}/revoke")->assertNotFound();
        $this->assertSame(RoleAssignment::ACTIVE, $assignment->refresh()->state);
    }

    public function test_address_only_for_namesakes(): void
    {
        $one = $this->staff('max1', 'Max Muster', $this->schuleA);
        $this->signIn($this->anna);
        $this->page('/portal/schule/personen/'.$this->membership($one)->id, 'school/person', fn (AssertableInertia $p) => $p->where('person.email', null));
        $this->staff('max2', 'Max Muster', $this->schuleA);
        $this->page('/portal/schule/personen/'.$this->membership($one)->id, 'school/person', fn (AssertableInertia $p) => $p->where('person.email', 'max1@schule.example'));
    }

    public function test_confirm_a_proposal_as_member_and_request_the_admin_role(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $membership = $this->membership($new);
        $membership->update(['status' => Membership::PROPOSED, 'org_role' => 'admin']);
        $this->signIn($this->anna);

        $this->post("/portal/schule/personen/{$membership->id}/bestaetigen", [])->assertSessionHasErrors('staff');
        $this->post("/portal/schule/personen/{$membership->id}/bestaetigen", ['staff' => true, 'admin' => true])->assertSessionHas('success');
        $this->assertSame([Membership::CONFIRMED, 'member'], [$membership->refresh()->status, $membership->org_role]);
        $request = RoleAssignment::query()->where('account_id', $new->id)->sole();
        $this->assertSame(['org_admin', RoleAssignment::REQUESTED], [$request->function_role, $request->state]);

        // die beantragende Person genehmigt nicht selbst
        $this->post("/portal/schule/zuweisungen/{$request->id}/approve")->assertSessionHas('error');
        $this->signIn($this->beat);
        $this->page('/portal/schule/antraege', 'school/requests', fn (AssertableInertia $p) => $p->has('requests', 1)->where('requests.0.person', 'Nora Neu')->where('requests.0.blocked', null)->where('requests.0.requested_by', 'Anna Admin'));
        $this->post("/portal/schule/zuweisungen/{$request->id}/approve")->assertSessionHas('success');
        $this->assertSame(RoleAssignment::ACTIVE, $request->refresh()->state);
        $this->assertSame('admin', $membership->refresh()->org_role);
        $this->assertTrue($this->audited('ident.portal.member.confirmed'));
        $this->assertTrue($this->audited('ident.portal.assignment.approved'));
    }

    public function test_reject_deletes_the_proposal(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $membership = $this->membership($new);
        $this->signIn($this->anna);
        $this->post("/portal/schule/personen/{$membership->id}/ablehnen")->assertSessionHas('error');
        $membership->update(['status' => Membership::PROPOSED]);
        $this->post("/portal/schule/personen/{$membership->id}/ablehnen")->assertRedirect(route('portal.people'))->assertSessionHas('success');
        $this->assertModelMissing($membership);
        $this->assertModelExists($new);
    }

    public function test_grant_suspend_resume_and_revoke_a_role(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $url = '/portal/schule/personen/'.$this->membership($new)->id;
        $this->signIn($this->anna);
        $this->page($url, 'school/person', fn (AssertableInertia $p) => $p->where('person.name', 'Nora Neu')->has('options')->where('options', fn ($options) => collect($options)->contains('key', 'pedagogy.teacher')
            && ! collect($options)->contains(fn ($o) => str_starts_with($o['key'], 'pupil') || str_starts_with($o['key'], 'parent'))));

        $this->post("{$url}/rollen", ['role' => 'pedagogy.teacher', 'until' => '2099-07-31'])->assertSessionHas('success');
        $assignment = RoleAssignment::query()->where('account_id', $new->id)->sole();
        $this->assertSame([RoleAssignment::ACTIVE, 'portal'], [$assignment->state, $assignment->operator]);
        $this->assertStringStartsWith('portal/', $assignment->order_reference);
        $this->page($url, 'school/person', fn (AssertableInertia $p) => $p->has('assignments', 1)->where('assignments.0.until', '2099-07-31')->where('assignments.0.requested_by', 'Anna Admin')->where('assignments.0.effects.0.rights', ['Begriffe lesen']));
        $this->post("{$url}/rollen", ['role' => 'pedagogy.teacher'])->assertSessionHas('error');

        foreach (['suspend' => RoleAssignment::SUSPENDED, 'resume' => RoleAssignment::ACTIVE, 'revoke' => RoleAssignment::REVOKED] as $action => $state) {
            $this->post("/portal/schule/zuweisungen/{$assignment->id}/{$action}")->assertSessionHas('success');
            $this->assertSame($state, $assignment->refresh()->state);
        }
        $this->page($url, 'school/person', fn (AssertableInertia $p) => $p->has('assignments', 0)->has('past', 1));
    }

    public function test_the_same_role_again_only_for_another_scope_or_a_later_period(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $url = '/portal/schule/personen/'.$this->membership($new)->id;
        $this->signIn($this->anna);
        $class = ['role' => 'pedagogy.teacher', 'scope' => 'class', 'scope_id' => '4B', 'until' => now()->addDays(20)->toDateString()];
        $this->post("{$url}/rollen", $class)->assertSessionHas('success');
        $this->post("{$url}/rollen", $class)->assertSessionHas('error');   // Grossbuchstaben in der Kennung zählen mit
        $this->post("{$url}/rollen", [...$class, 'scope_id' => '4C'])->assertSessionHas('success');
        $this->post("{$url}/rollen", [...$class, 'from' => now()->addDays(20)->toDateString(), 'until' => now()->addDays(40)->toDateString()])->assertSessionHas('error');
        $this->post("{$url}/rollen", [...$class, 'from' => now()->addDays(21)->toDateString(), 'until' => now()->addDays(40)->toDateString()])->assertSessionHas('success');
        $this->assertSame(3, RoleAssignment::query()->where('account_id', $new->id)->count());

        // eigener Bereich: Die Fortsetzung gilt erst später
        $this->flushSession();
        $this->login('neu');
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->where('memberships.0.roles', fn ($roles) => collect($roles)->pluck('future')->all() === [false, false, true]));

        // nach dem Ablauf steht der letzte Tag da, nicht der Tag danach
        $last = now()->addDays(20)->setTimezone('Europe/Zurich')->toDateString();
        $this->travel(22)->days();
        $this->signIn($this->anna);
        $this->page($url, 'school/person', fn (AssertableInertia $p) => $p->has('assignments', 1)->has('past', 2)->where('past.0.ended', $last));
    }

    public function test_messages_about_inputs_are_german(): void
    {
        $this->signIn($this->anna);
        $url = '/portal/schule/personen/'.$this->membership($this->beat)->id.'/rollen';
        $this->post($url, ['role' => 'pedagogy.teacher', 'scope_id' => str_repeat('k', 101)])->assertSessionHasErrors(['scope_id' => 'Höchstens 100 Zeichen.']);
    }

    public function test_sensitive_roles_wait_for_a_second_person(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $this->signIn($this->anna);
        $this->post('/portal/schule/personen/'.$this->membership($new)->id.'/rollen', ['role' => 'administration.clerk', 'until' => now()->addMonths(3)->toDateString()])->assertSessionHas('success');
        $assignment = RoleAssignment::query()->where('account_id', $new->id)->sole();
        $this->assertSame(RoleAssignment::REQUESTED, $assignment->state);
        // zurückziehen durch die beantragende Person
        $this->post("/portal/schule/zuweisungen/{$assignment->id}/reject")->assertSessionHas('success');
        $this->assertSame(RoleAssignment::REJECTED, $assignment->refresh()->state);
    }

    public function test_nobody_changes_the_own_account(): void
    {
        $own = $this->membership($this->anna);
        $assignment = RoleAssignment::query()->where('account_id', $this->anna->id)->sole();
        $this->signIn($this->anna);
        $this->page("/portal/schule/personen/{$own->id}", 'school/person', fn (AssertableInertia $p) => $p->where('person.self', true)->where('options', []));
        $this->post("/portal/schule/personen/{$own->id}/rollen", ['role' => 'pedagogy.teacher'])->assertSessionHas('error');
        $this->post("/portal/schule/personen/{$own->id}/entziehen")->assertSessionHas('error');
        $this->post("/portal/schule/zuweisungen/{$assignment->id}/revoke")->assertSessionHas('error');
        $this->assertSame(RoleAssignment::ACTIVE, $assignment->refresh()->state);
        $this->assertTrue($this->audited('ident.portal.refused', 'denied'));
    }

    public function test_revoking_a_membership_ends_all_roles(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA, $this->schuleB);
        $here = $this->install($new, 'pedagogy.teacher');
        $there = $this->install($new, 'pedagogy.teacher', $this->schuleB);
        $this->signIn($this->anna);
        $this->post('/portal/schule/personen/'.$this->membership($new)->id.'/entziehen')->assertSessionHas('success');
        $this->assertSame([RoleAssignment::REVOKED, RoleAssignment::ACTIVE], [$here->refresh()->state, $there->refresh()->state]);
        $this->assertSame(Membership::REJECTED, $this->membership($new)->refresh()->status);
    }

    public function test_reader_roles_see_but_do_not_change(): void
    {
        $auditor = $this->staff('rita', 'Rita Revision', $this->schuleA);
        $this->install($auditor, 'governance.auditor');
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $this->signIn($auditor);
        $rights = [];
        $this->page('/portal/schule', 'school/overview', function (AssertableInertia $p) use (&$rights): void {
            $rights = $p->toArray()['props']['school']['rights'];
        });
        $this->assertNotContains('access.assignments.create', $rights);
        $this->post('/portal/schule/personen/'.$this->membership($new)->id.'/rollen', ['role' => 'pedagogy.teacher'])->assertForbidden();
        $this->post('/portal/schule/einladungen', ['addresses' => ['x@schule.example'], 'staff' => true])->assertForbidden();
        $this->assertDatabaseMissing('role_assignments', ['account_id' => $new->id]);
    }

    public function test_own_roles_do_not_open_the_administration(): void
    {
        $member = $this->staff('mia', 'Mia Mitglied', $this->schuleA);
        $this->install($member, 'pedagogy.teacher');
        $this->login('mia');
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->where('memberships.0.manages', false)->where('memberships.0.roles.0.state', 'active'));
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id])->assertSessionHas('error');
    }

    public function test_the_admin_role_follows_begin_end_and_suspension(): void
    {
        $role = fn (): string => (string) $this->membership($this->beat)->org_role;
        $run = fn () => $this->artisan('ident:assign', ['action' => 'prune', '--operator' => 'planer'])->assertSuccessful();
        $assignment = RoleAssignment::query()->where('account_id', $this->beat->id)->sole();
        $run();
        $this->assertSame('admin', $role());
        $assignment->forceFill(['valid_until' => now()->addDay()])->save();
        $run();
        $this->assertSame('admin', $role());
        $this->travel(2)->days();
        $run();
        $this->assertSame('member', $role());
        $assignment->forceFill(['valid_until' => null, 'valid_from' => now()->addDay()])->save();
        $run();
        $this->assertSame('member', $role());
        $this->travel(2)->days();
        $run();
        $this->assertSame('admin', $role());
        $assignment->forceFill(['state' => RoleAssignment::SUSPENDED])->save();
        $run();
        $this->assertSame('member', $role());
        // ohne Zuweisung entstandene Admin-Rollen bleiben, ebenso solche, die erst nach deren Ende entstanden sind
        $assignment->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => now()])->save();
        $this->travel(1)->hours();
        $this->membership($this->beat)->update(['org_role' => 'admin', 'admin_since' => now()]);
        $run();
        $this->assertSame('admin', $role());
    }

    public function test_old_admin_roles_are_reported_and_no_longer_created_beside_the_portal(): void
    {
        $old = $this->staff('alt', 'Alma Alt', $this->schuleB);
        $membership = $this->membership($old, $this->schuleB);
        $this->artisan('ident:confirm', ['membership' => $membership->id, '--admin' => true, '--operator' => 'op-1'])->assertSuccessful();   // ohne Portal wie bisher
        $this->artisan('ident:assign', ['action' => 'admins', '--operator' => 'op-1'])->expectsOutputToContain('ohne Zuweisung')->assertSuccessful();
        $this->assertSame([['organization_id' => $this->schuleB->id, 'account_id' => $old->id, 'gap' => 'role_only']], app(Memberships::class)->adminGaps());
        $this->assertSame([], app(Memberships::class)->adminGaps($this->schuleA->id));
        $this->install($old, 'org_admin', $this->schuleB);
        $membership->refresh()->update(['org_role' => 'member']);
        $this->assertSame('assignment_only', app(Memberships::class)->adminGaps()[0]['gap']);

        $new = $this->membership($this->staff('neu', 'Nora Neu', $this->schuleA));
        $this->artisan('ident:confirm', ['membership' => $new->id, '--admin' => true, '--operator' => 'op-1'])->expectsOutputToContain('ident:first-admin')->assertFailed();
        $this->assertSame('member', $new->refresh()->org_role);
        // auch ein Vorschlag aus Edulog als Admin wird hier nur Mitglied
        $new->update(['status' => Membership::PROPOSED, 'org_role' => 'admin', 'source' => 'edulog']);
        $this->artisan('ident:confirm', ['membership' => $new->id, '--operator' => 'op-1'])->assertSuccessful();
        $this->assertSame([Membership::CONFIRMED, 'member'], [$new->refresh()->status, $new->org_role]);
    }

    public function test_reviews(): void
    {
        $new = $this->staff('neu', 'Nora Neu', $this->schuleA);
        $assignment = $this->install($new, 'pedagogy.teacher');
        $assignment->forceFill(['valid_from' => now()->subYears(2), 'created_at' => now()->subYears(2)])->save();
        $this->travelTo(now()->setDate((int) now()->format('Y') + 1, 6, 15));
        $this->signIn($this->anna);
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->has('due')->where('due', fn ($due) => collect($due)->contains('person', 'Nora Neu')));
        $this->post("/portal/schule/zuweisungen/{$assignment->id}/review")->assertSessionHas('success');
        $this->assertNotNull($assignment->refresh()->reviewed_at);
    }

    private function membership(Account $account, ?Organization $organization = null): Membership
    {
        return Membership::query()->where('account_id', $account->id)->where('organization_id', ($organization ?? $this->schuleA)->id)->sole();
    }
}
