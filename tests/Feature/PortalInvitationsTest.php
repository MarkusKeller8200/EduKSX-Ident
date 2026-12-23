<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invitation;
use App\Models\Membership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->post('/portal/einladung/annehmen', ['notice' => true])->assertRedirect(route('portal.home'))->assertSessionHas('success');

        $account = Account::query()->where('subject', 'neu')->sole();
        $this->assertSame([Membership::PROPOSED, 'member', 'invitation'], array_values(Membership::query()->where('account_id', $account->id)->sole()->only(['status', 'org_role', 'source'])));
        $invitation = Invitation::query()->sole();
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
            $this->post('/portal/einladung/annehmen', ['notice' => true])->assertSessionHas('success');
            $this->assertSame($status, Membership::query()->whereHas('account', fn ($q) => $q->where('subject', $subject))->sole()->status);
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
        $this->post('/portal/einladung/annehmen', ['notice' => true])->assertSessionHas('error');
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
        $this->post('/portal/einladung/annehmen', ['notice' => true])->assertSessionHas('error');
        $this->assertSame(Invitation::OPEN, Invitation::query()->sole()->state);
    }

    private function invite(string $address): string
    {
        $issued = $this->post('/portal/schule/einladungen', ['addresses' => [$address], 'staff' => true])->assertOk()->inertiaProps('issued');
        $this->assertCount(1, $issued['created']);
        $this->assertStringStartsWith(route('portal.invitation').'#', $issued['created'][0]['link']);

        return explode('#', $issued['created'][0]['link'])[1];
    }

    /** Einladung erstellen und danach ohne Sitzung weiterfahren wie die eingeladene Person. */
    private function invited(string $address): string
    {
        $this->signIn($this->anna);
        $token = $this->invite($address);
        $this->flushSession();

        return $token;
    }
}
