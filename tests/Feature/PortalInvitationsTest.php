<?php

namespace Tests\Feature;

use App\Mail\PortalMessageMail;
use App\Models\Account;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\RoleAssignment;
use App\Portal\PortalInvitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Einladungen (#152, EL1–EL13, SL1–SL3). */
class PortalInvitationsTest extends TestCase
{
    use PortalFixtures, RefreshDatabase;

    public function test_links_appear_once_and_only_hashes_are_stored(): void
    {
        $this->signIn($this->anna);
        $token = $this->invite('Neu@Schule.example');
        $row = (array) DB::table('invitations')->sole();
        $this->assertSame(hash('sha256', $token), $row['token_hash']);
        $this->assertStringNotContainsStringIgnoringCase('schule.example', (string) $row['email']);
        $this->page('/portal/schule/einladungen', 'school/invitations', fn (AssertableInertia $p) => $p->where('issued', null)->has('open', 1)->where('open.0.email', 'neu@schule.example')->where('free', 49))
            ->assertDontSee($token);
        $log = json_encode(DB::table('security_events')->where('action', 'like', 'ident.portal.%')->get());
        $this->assertStringNotContainsString('neu@schule.example', (string) $log);
    }

    public function test_bulk_skips_members_duplicates_and_invalid_addresses(): void
    {
        $this->signIn($this->anna);
        $this->invite('offen@schule.example');
        $issued = $this->post('/portal/schule/einladungen', ['staff' => true, 'addresses' => ['a@schule.example', 'A@schule.example ', 'kaputt', 'beat@schule.example', 'offen@schule.example', '']])->assertOk()->inertiaProps('issued');
        $this->assertSame(['a@schule.example'], array_column($issued['created'], 'email'));
        $this->assertSame(['kaputt', 'beat@schule.example', 'offen@schule.example'], array_column($issued['skipped'], 'email'));
    }

    public function test_old_open_invitations_stay_in_the_list(): void
    {
        $this->signIn($this->anna);
        $this->invite('alt@schule.example');
        $old = Invitation::query()->sole();
        $row = [...$old->getAttributes(), 'state' => Invitation::WITHDRAWN, 'email' => null, 'email_hash' => null, 'token_hash' => null, 'created_at' => now()->addMinute()];
        Invitation::query()->insert(array_map(fn (int $i): array => [...$row, 'id' => (string) Str::uuid7()], range(1, 501)));
        $this->page('/portal/schule/einladungen', 'school/invitations', fn (AssertableInertia $p) => $p->has('open', 1)->has('ended', 500));
    }

    public function test_invitations_and_notices_go_by_mail_only_when_set_up(): void
    {
        Mail::fake();
        $this->signIn($this->anna);
        $data = ['staff' => true, 'mail' => true, 'addresses' => ['a@schule.example', 'b@schule.example']];
        // ohne echten Versandweg bleibt es beim Link, auch wenn der Schalter an ist: ein Protokoll darf den Link nie enthalten
        config(['ident.portal.mail' => true, 'mail.default' => 'log', 'mail.from.address' => 'ident@betrieb.example']);
        $this->page('/portal/schule/einladungen', 'school/invitations', fn (AssertableInertia $p) => $p->where('mail', false));
        $this->assertCount(1, $this->post('/portal/schule/einladungen', [...$data, 'addresses' => ['x@schule.example']])->assertOk()->inertiaProps('issued')['created']);
        Mail::assertNothingSent();

        config(['mail.default' => 'smtp']);
        $this->page('/portal/schule/einladungen', 'school/invitations', fn (AssertableInertia $p) => $p->where('mail', false));   // ohne Adresse von Ident
        config(['app.url' => 'https://ident.betrieb.example']);
        $issued = $this->post('/portal/schule/einladungen', $data)->assertOk()->inertiaProps('issued');
        $this->assertSame([['a@schule.example', 'b@schule.example'], [], false], [$issued['sent'], $issued['created'], $issued['failed']]);
        Mail::assertSent(PortalMessageMail::class, function (PortalMessageMail $mail): bool {
            $text = $mail->render();
            $this->assertStringContainsString('https://ident.betrieb.example/portal/einladung#', $text);
            $this->assertStringContainsString('https://schule-a.example/datenschutz', $text);
            $this->assertStringNotContainsString('Anna Admin', $text);

            return $mail->hasTo('a@schule.example') && $mail->hasSubject('Einladung: Schule Rollen A');
        });
        Mail::assertSentCount(2);
        $this->assertTrue($this->audited('ident.portal.invitation.mailed'));

        // Betroffene erfahren, was mit ihrer Zugehörigkeit geschieht (VS11)
        $member = Membership::query()->where('account_id', $this->staff('carla', 'Carla Beispiel', $this->schuleA)->id)->sole();
        $this->post("/portal/schule/personen/{$member->id}/entziehen")->assertSessionHas('success');
        $this->post("/portal/schule/personen/{$member->id}/bestaetigen", ['staff' => true])->assertSessionHas('success');
        foreach (['Zugehörigkeit beendet', 'Zugehörigkeit bestätigt'] as $subject) {
            Mail::assertSent(PortalMessageMail::class, fn (PortalMessageMail $mail): bool => $mail->hasTo('carla@schule.example') && $mail->hasSubject("{$subject}: Schule Rollen A"));
        }
    }

    public function test_a_failed_mail_leaves_the_link(): void
    {
        config(['app.url' => 'https://ident.betrieb.example', 'ident.portal.mail' => true, 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.from.address' => 'ident@betrieb.example']);
        $this->signIn($this->anna);
        $issued = $this->post('/portal/schule/einladungen', ['staff' => true, 'mail' => true, 'addresses' => ['a@schule.example', 'b@schule.example']])->assertOk()->inertiaProps('issued');
        $this->assertSame([[], true, 2], [$issued['sent'], $issued['failed'], count($issued['created'])]);
        $this->assertTrue($this->audited('ident.portal.invitation.mailed', 'failed'));
    }

    public function test_limits_and_declaration(): void
    {
        config(['ident.portal.invitations_per_day' => 2]);
        $this->signIn($this->anna);
        $this->post('/portal/schule/einladungen', ['addresses' => ['a@schule.example']])->assertSessionHasErrors('staff');
        $issued = $this->post('/portal/schule/einladungen', ['staff' => true, 'addresses' => ['a@schule.example', 'b@schule.example', 'c@schule.example']])->inertiaProps('issued');
        $this->assertCount(2, $issued['created']);
        $this->assertCount(1, $issued['skipped']);
        $this->schuleA->update(['privacy_notice_version' => null]);
        $this->post('/portal/schule/einladungen', ['staff' => true, 'addresses' => ['d@schule.example']])->assertRedirect()->assertSessionHas('error');
    }

    public function test_accept_creates_account_and_waiting_membership(): void
    {
        $token = $this->invited('neu@schule.example');
        $this->page('/portal/einladung', 'invitation', fn (AssertableInertia $p) => $p->where('invitation', null));
        $this->post('/portal/einladung', ['token' => 'falsch'])->assertSessionHas('error');
        $this->post('/portal/einladung', ['token' => $token])->assertRedirect(route('portal.invitation'));
        $this->page('/portal/einladung', 'invitation', fn (AssertableInertia $p) => $p->where('invitation.organization', 'Schule Rollen A')->where('invitation.notice.version', '2026-12')->where('identity', null));

        $this->ident->extraClaims = ['name' => 'Nora Neu', 'email' => 'neu@schule.example', 'email_verified' => true];
        $this->login('neu')->assertRedirect(route('portal.invitation'));
        $this->assertDatabaseMissing('accounts', ['subject' => 'neu']);
        $this->page('/portal/einladung', 'invitation', fn (AssertableInertia $p) => $p->where('identity.name', 'Nora Neu'));
        $this->post('/portal/einladung/annehmen')->assertSessionHasErrors('notice');
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12'])->assertRedirect(route('portal.home'))->assertSessionHas('success');

        $account = Account::query()->where('subject', 'neu')->sole();
        $this->assertSame([Membership::PROPOSED, 'member', 'invitation'], array_values(Membership::query()->where('account_id', $account->id)->sole()->only(['status', 'org_role', 'source'])));
        $invitation = Invitation::query()->sole();
        $this->assertSame([Invitation::SAME_ADDRESS, '2026-12'], [$invitation->address_match, $invitation->notice_version]);
        $this->assertSame([Invitation::ACCEPTED, null, null, null], [$invitation->state, $invitation->email, $invitation->email_hash, $invitation->token_hash]);
        $this->page('/portal', 'home', fn (AssertableInertia $p) => $p->where('auth.name', 'Nora Neu')->where('memberships.0.status', 'proposed'));
        $this->post('/portal/einladung', ['token' => $token])->assertSessionHas('error');
    }

    public function test_trusted_matching_address_confirms_at_once(): void
    {
        config(['ident.portal.trust_verified_email' => true]);
        foreach ([['neu', 'neu@schule.example', true, Membership::CONFIRMED], ['zwei', 'andere@schule.example', true, Membership::PROPOSED], ['drei', 'drei@schule.example', false, Membership::PROPOSED]] as [$subject, $email, $verified, $status]) {
            $token = $this->invited($subject.'@schule.example');
            $this->post('/portal/einladung', ['token' => $token]);
            $this->ident->extraClaims = ['name' => 'Person', 'email' => $email, 'email_verified' => $verified];
            $this->login($subject);
            $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12'])->assertSessionHas('success');
            $this->assertSame($status, Membership::query()->whereHas('account', fn ($q) => $q->where('subject', $subject))->sole()->status);
            $this->assertSame($verified, Account::query()->where('subject', $subject)->sole()->email_confirmed_at !== null);   // #260
        }
    }

    /** EL2 (#257): Die vorgemerkte Rolle gilt erst nach Annahme und Bestätigung. */
    public function test_a_noted_role_waits_for_acceptance_and_confirmation(): void
    {
        $token = $this->invited('neu@schule.example', 'pedagogy.teacher');
        $this->assertSame(0, RoleAssignment::query()->where('function_role', 'pedagogy.teacher')->count());
        $account = $this->acceptAs($token, 'neu', 'neu@schule.example', 'Lehrperson');
        $this->assertSame(0, $account->hasMany(RoleAssignment::class)->count());

        $member = Membership::query()->where('account_id', $account->id)->sole();
        $this->signIn($this->beat);
        $this->page("/portal/schule/personen/{$member->id}", 'school/person', fn (AssertableInertia $p) => $p->where('noted', 'Lehrperson'));
        $this->post("/portal/schule/personen/{$member->id}/bestaetigen", ['staff' => true, 'noted' => true])->assertSessionHas('success');
        $given = RoleAssignment::query()->where('account_id', $account->id)->sole();
        $this->assertSame(['pedagogy.teacher', RoleAssignment::ACTIVE, $this->beat->id], [$given->function_role, $given->state, $given->requested_by]);
        $this->page("/portal/schule/personen/{$member->id}", 'school/person', fn (AssertableInertia $p) => $p->where('noted', null));
        $this->assertNull(Invitation::query()->sole()->noted_role);
    }

    public function test_a_noted_role_with_a_trusted_address(): void
    {
        config(['ident.portal.trust_verified_email' => true]);
        $account = $this->acceptAs($this->invited('neu@schule.example', 'pedagogy.teacher'), 'neu', 'neu@schule.example');
        $given = RoleAssignment::query()->where('account_id', $account->id)->sole();
        $this->assertSame([RoleAssignment::ACTIVE, $this->anna->id], [$given->state, $given->requested_by]);
        $this->assertTrue($this->audited('ident.portal.assignment.granted'));

        // andere Adresse: nichts entsteht ohne die Schule
        $other = $this->acceptAs($this->invited('zwei@schule.example', 'pedagogy.teacher'), 'zwei', 'andere@schule.example');
        $this->assertSame(0, RoleAssignment::query()->where('account_id', $other->id)->count());

        // die einladende Person darf inzwischen nicht mehr vergeben: der Vermerk bleibt für die Schule
        $token = $this->invited('drei@schule.example', 'pedagogy.teacher');
        DB::table('account_locks')->insert(['account_id' => $this->anna->id, 'cause' => 'locked', 'created_at' => now()]);
        $third = $this->acceptAs($token, 'drei', 'drei@schule.example');
        $this->assertSame(0, RoleAssignment::query()->where('account_id', $third->id)->count());
        $this->assertSame('pedagogy.teacher', PortalInvitations::noted((string) $this->schuleA->id, $third->id)?->noted_role);
    }

    public function test_a_role_that_became_sensitive_turns_into_a_request(): void
    {
        config(['ident.portal.trust_verified_email' => true]);
        $token = $this->invited('neu@schule.example', 'pedagogy.teacher');
        Invitation::query()->update(['noted_role' => 'administration.clerk']);   // wie nach einer geänderten Zuordnung
        $account = $this->acceptAs($token, 'neu', 'neu@schule.example');
        $this->assertSame(RoleAssignment::REQUESTED, RoleAssignment::query()->where('account_id', $account->id)->sole()->state);
    }

    public function test_which_roles_can_be_noted_and_that_they_lapse(): void
    {
        $this->signIn($this->anna);
        $offered = array_column($this->get('/portal/schule/einladungen')->inertiaProps('roles'), 'key');
        $this->assertContains('pedagogy.teacher', $offered);
        foreach (['org_admin', 'administration.clerk', 'governance.auditor', 'external.therapist', 'pedagogy.intern', 'transition.teacher', 'gibt.es.nicht'] as $role) {
            $this->assertNotContains($role, $offered);
            $this->post('/portal/schule/einladungen', ['staff' => true, 'role' => $role, 'addresses' => ['x@schule.example']])->assertRedirect()->assertSessionHas('error');
        }
        $this->post('/portal/schule/einladungen', ['staff' => true, 'role' => 'pedagogy.teacher', 'addresses' => ['x@schule.example', 'y@schule.example']])->assertSessionHas('error');   // SL1
        $this->assertSame(0, Invitation::query()->count());

        foreach (['withdraw', 'decline', 'expire'] as $i => $way) {
            $token = $this->invited("p{$i}@schule.example", 'pedagogy.teacher');
            $open = Invitation::query()->where('state', Invitation::OPEN)->sole();
            $this->assertSame('pedagogy.teacher', $open->noted_role);
            if ($way === 'withdraw') {
                $this->signIn($this->anna);
                $this->post("/portal/schule/einladungen/{$open->id}/zurueckziehen");
            } elseif ($way === 'decline') {
                $this->post('/portal/einladung', ['token' => $token]);
                $this->post('/portal/einladung/ablehnen');
            } else {
                $this->travel(15)->days();
                app(PortalInvitations::class)->maintain();
            }
            $this->assertNotSame(Invitation::OPEN, $open->refresh()->state);
            $this->assertNull($open->noted_role);
        }
    }

    public function test_decline_needs_no_login_and_leaves_nothing(): void
    {
        $token = $this->invited('neu@schule.example');
        $accounts = Account::query()->count();
        $this->post('/portal/einladung', ['token' => $token]);
        $this->post('/portal/einladung/ablehnen')->assertSessionHas('success');
        $this->assertSame(Invitation::DECLINED, Invitation::query()->sole()->state);
        $this->assertSame($accounts, Account::query()->count());
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12'])->assertSessionHas('error');
    }

    public function test_later_keeps_the_invitation_and_frees_the_login(): void
    {
        $token = $this->invited('neu@schule.example');
        $this->post('/portal/einladung', ['token' => $token]);
        $this->login('beat')->assertRedirect(route('portal.invitation'));
        $this->post('/portal/einladung/spaeter')->assertRedirect(route('portal.login'));
        $this->assertSame(Invitation::OPEN, Invitation::query()->sole()->state);
        $this->login('beat')->assertRedirect(route('portal.home'));
    }

    public function test_an_expired_invitation_does_not_block_the_address(): void
    {
        $this->invited('neu@schule.example');
        Invitation::query()->sole()->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->invited('neu@schule.example');
        $this->assertEqualsCanonicalizing([Invitation::EXPIRED, Invitation::OPEN], Invitation::query()->pluck('state')->all());
    }

    public function test_decline_says_when_the_invitation_is_no_longer_open(): void
    {
        $token = $this->invited('neu@schule.example');
        $this->post('/portal/einladung', ['token' => $token]);
        Invitation::query()->sole()->forceFill(['state' => Invitation::WITHDRAWN, 'email' => null, 'email_hash' => null, 'token_hash' => null])->save();
        $this->post('/portal/einladung/ablehnen')->assertSessionHas('error');
    }

    public function test_withdraw_ends_the_link(): void
    {
        $this->signIn($this->anna);
        $token = $this->invite('neu@schule.example');
        $this->post('/portal/schule/einladungen/'.Invitation::query()->sole()->id.'/zurueckziehen')->assertSessionHas('success');
        $this->flushSession();
        $this->post('/portal/einladung', ['token' => $token])->assertSessionHas('error');
    }

    public function test_maintenance_expires_and_deletes(): void
    {
        $this->invited('neu@schule.example');
        $this->travel(15)->days();
        $this->artisan('ident:invitation', ['action' => 'maintain'])->assertSuccessful();
        $invitation = Invitation::query()->sole();
        $this->assertSame([Invitation::EXPIRED, null], [$invitation->state, $invitation->email]);
        $this->travel(31)->days();
        $this->artisan('ident:invitation', ['action' => 'maintain'])->assertSuccessful();
        $this->assertDatabaseCount('invitations', 0);
        $this->artisan('ident:invitation', ['action' => 'anders'])->assertFailed();
    }

    public function test_existing_membership_stays_and_locked_accounts_cannot_accept(): void
    {
        $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $token = $this->invited('privat@fremd.example');
        $this->post('/portal/einladung', ['token' => $token]);
        $this->login('fremd');
        DB::table('account_locks')->insert(['account_id' => Account::query()->where('subject', 'fremd')->value('id'), 'cause' => 'deactivated', 'created_at' => now()]);
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12'])->assertSessionHas('error');
        $this->assertSame(Invitation::OPEN, Invitation::query()->sole()->state);
    }

    public function test_a_closed_portal_ends_open_invitations(): void
    {
        $token = $this->invited('neu@schule.example');
        $this->schuleA->update(['portal_enabled_at' => null]);
        $this->post('/portal/einladung', ['token' => $token])->assertSessionHas('error');
        $this->schuleA->update(['portal_enabled_at' => now()]);
        $this->post('/portal/einladung', ['token' => $token])->assertSessionMissing('error');
        $this->operators('ab:'.$this->beat->id);
        $this->flushSession();
        $this->login('beat');
        $this->post("/portal/betrieb/schulen/{$this->schuleA->id}/portal", ['enabled' => false, 'order' => 'A-9'])->assertSessionHas('success');
        $invitation = Invitation::query()->sole();
        $this->assertSame([Invitation::WITHDRAWN, null, null, null], [$invitation->state, $invitation->email, $invitation->email_hash, $invitation->token_hash]);
    }

    public function test_a_new_notice_has_to_be_read_again(): void
    {
        $token = $this->invited('neu@schule.example');
        $this->post('/portal/einladung', ['token' => $token]);
        $this->ident->extraClaims = ['name' => 'Nora Neu', 'email' => 'neu@schule.example'];
        $this->login('neu');
        $this->schuleA->update(['privacy_notice_version' => '2027-01']);
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12'])->assertSessionHas('error');
        $this->assertDatabaseMissing('accounts', ['subject' => 'neu']);
        $this->page('/portal/einladung', 'invitation', fn (AssertableInertia $p) => $p->where('invitation.notice.version', '2027-01'));
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2027-01'])->assertSessionHas('success');
        $this->assertSame('2027-01', Invitation::query()->sole()->notice_version);
        $this->assertStringContainsString('2027-01', (string) DB::table('security_events')->where('action', 'ident.portal.invitation.accepted')->value('details'));
    }

    public function test_another_address_is_shown_and_a_rejected_person_is_deleted(): void
    {
        $token = $this->invited('neu@schule.example');
        $this->post('/portal/einladung', ['token' => $token]);
        $this->ident->extraClaims = ['name' => 'Nora Neu', 'email' => 'privat@andere.example', 'email_verified' => true];
        $this->login('neu');
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12']);
        $account = Account::query()->where('subject', 'neu')->sole();
        $membership = Membership::query()->where('account_id', $account->id)->sole();
        $this->signIn($this->anna);
        $this->page("/portal/schule/personen/{$membership->id}", 'school/person', fn (AssertableInertia $p) => $p->where('person.address_match', 'other')->where('person.email', null));
        $this->post("/portal/schule/personen/{$membership->id}/ablehnen")->assertSessionHas('success');
        $this->assertNotNull($account->refresh()->unassigned_since);
        $this->travel(29)->days();
        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();
        $this->assertModelExists($account);
        $this->travel(2)->days();
        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();
        $this->assertModelMissing($account);
        $this->assertModelExists($this->anna);
    }

    public function test_a_rejected_person_with_another_school_stays(): void
    {
        $account = $this->staff('fremd', 'Fritz Fremd', $this->schuleB);
        $account->update(['unassigned_since' => now()->subDays(40)]);
        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();
        $this->assertNull($account->refresh()->unassigned_since);
    }

    private function acceptAs(string $token, string $subject, string $email, ?string $shown = null): Account
    {
        $this->post('/portal/einladung', ['token' => $token]);
        $this->ident->extraClaims = ['name' => 'Nora Neu', 'email' => $email, 'email_verified' => true];
        $this->login($subject);
        if ($shown !== null) {
            $this->page('/portal/einladung', 'invitation', fn (AssertableInertia $p) => $p->where('invitation.role', $shown));
        }
        $this->post('/portal/einladung/annehmen', ['notice' => true, 'version' => '2026-12'])->assertSessionHas('success');

        return Account::query()->where('subject', $subject)->sole();
    }

    private function invite(string $address, ?string $role = null): string
    {
        $issued = $this->post('/portal/schule/einladungen', ['addresses' => [$address], 'staff' => true, 'role' => $role])->assertOk()->inertiaProps('issued');
        $this->assertCount(1, $issued['created']);
        $this->assertStringStartsWith(route('portal.invitation').'#', $issued['created'][0]['link']);

        return explode('#', $issued['created'][0]['link'])[1];
    }

    /** Einladung erstellen und danach ohne Sitzung weiterfahren wie die eingeladene Person. */
    private function invited(string $address, ?string $role = null): string
    {
        $this->signIn($this->anna);
        $token = $this->invite($address, $role);
        $this->flushSession();

        return $token;
    }
}
