<?php

namespace Tests\Feature;

use App\Access\AssignmentReview;
use App\Membership\ListComparison;
use App\Membership\MembershipTerms;
use App\Models\Account;
use App\Models\Membership;
use App\Models\MembershipRemoval;
use App\Models\RoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Austritte (#260, KONZEPT-IDENT ZK9, SL4): befristete Zugehörigkeiten und Vergleich mit einer neuen Liste. Nur erfundene Daten. */
final class MembershipTermsTest extends TestCase
{
    use PortalFixtures { setUp as portal; }
    use RefreshDatabase;

    private const PAGE = '/portal/schule/austritte';

    protected function setUp(): void
    {
        Carbon::setTestNow('2027-02-01T10:00:00Z');
        $this->portal();
    }

    private function signInAt(Account $account): void
    {
        $this->ident->authTime = null;
        $this->signIn($account);
    }

    /** @param  array<string, mixed>  $account */
    private function invitedMember(string $subject, array $account = [], ?string $until = '2027-07-31T22:00:00Z'): Membership
    {
        $person = $this->staff($subject, ucfirst($subject), $this->schuleA);
        $person->forceFill(['email' => "{$subject}@schule.example", 'email_confirmed_at' => now(), ...$account])->save();
        $member = Membership::query()->where('account_id', $person->id)->sole();
        $member->forceFill(['source' => 'invitation', 'valid_until' => $until])->save();

        return $member;
    }

    private function stateOf(Membership $member): string
    {
        return (string) $member->refresh()->status;
    }

    public function test_confirming_an_invited_person_limits_to_the_school_year(): void
    {
        $this->signIn($this->anna);
        foreach ([['neu', [], '2027-07-31T22:00:00+00:00'], ['edu', ['edulog_tech_id' => 'tech-1'], null]] as [$subject, $account, $end]) {
            $member = $this->invitedMember($subject, $account, null);
            $member->update(['status' => Membership::PROPOSED]);
            $this->post("/portal/schule/personen/{$member->id}/bestaetigen", ['staff' => true])->assertSessionHas('success');
            $this->assertSame($end, $member->refresh()->valid_until?->toIso8601String());
        }
        // ab dem 1. Juni gilt eine Bestätigung schon für das nächste Schuljahr
        $this->assertSame('2027-07-31T22:00:00+00:00', MembershipTerms::end()->toIso8601String());
        Carbon::setTestNow('2027-05-31T22:00:00Z');
        $this->assertSame('2028-07-31T22:00:00+00:00', MembershipTerms::end()->toIso8601String());
    }

    public function test_without_confirmation_it_ends_on_the_day(): void
    {
        $old = $this->invitedMember('alt', [], null);   // von vor dieser Version: erst befristen, nie gleich beenden
        $edulog = $this->invitedMember('edu', ['edulog_tech_id' => 'tech-1'], null);
        $this->install(Account::query()->findOrFail($old->account_id), 'pedagogy.teacher');
        $this->artisan('ident:membership-terms')->assertSuccessful();
        $this->assertSame('2027-07-31T22:00:00+00:00', $old->refresh()->valid_until?->toIso8601String());
        $this->assertNull($edulog->refresh()->valid_until);

        Carbon::setTestNow('2027-07-31T21:59:00Z');
        $this->artisan('ident:membership-terms')->assertSuccessful();
        $this->assertSame(Membership::CONFIRMED, $this->stateOf($old));
        Carbon::setTestNow('2027-07-31T22:00:00Z');
        $this->artisan('ident:membership-terms')->assertSuccessful();
        $this->assertSame(Membership::REJECTED, $this->stateOf($old));
        $this->assertSame(RoleAssignment::REVOKED, RoleAssignment::query()->where('account_id', $old->account_id)->sole()->state);
        $this->assertSame(Membership::CONFIRMED, $this->stateOf($edulog));
        $this->assertTrue($this->audited('ident.membership.expired'));
    }

    public function test_only_the_review_extends(): void
    {
        $member = $this->invitedMember('lea');
        $own = Membership::query()->where('account_id', $this->anna->id)->sole();
        $own->forceFill(['source' => 'invitation', 'valid_until' => '2027-07-31T22:00:00Z'])->save();
        $url = "/portal/schule/personen/{$member->id}/verlaengern";
        $this->signIn($this->anna);
        $this->page("/portal/schule/personen/{$member->id}", 'school/person', fn (AssertableInertia $p) => $p->where('person.until', '2027-07-31'));
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->has('members', 0));
        $this->post($url)->assertSessionHas('error');

        Carbon::setTestNow('2027-06-02T10:00:00Z');
        $this->signInAt($this->anna);
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', fn (AssertableInertia $p) => $p->has('members', 2)->where('members.1.until', '2027-07-31'));
        app(AssignmentReview::class)->run();
        $this->assertSame(4, (int) DB::table('access_notices')->where('kind', 'review_due')->value('reviews_open'));   // zwei Rollen, zwei Zugehörigkeiten
        $this->post($url)->assertSessionHas('success');
        $this->assertSame('2028-07-31T22:00:00+00:00', $member->refresh()->valid_until?->toIso8601String());
        $this->post("/portal/schule/personen/{$own->id}/verlaengern")->assertSessionHas('error');   // nie die eigene
        $this->assertTrue($this->audited('ident.portal.member.extended'));
    }

    public function test_the_last_admin_stays_and_is_reported_once(): void
    {
        foreach ([$this->anna, $this->beat] as $admin) {
            Membership::query()->where('account_id', $admin->id)->sole()->forceFill(['source' => 'invitation', 'valid_until' => '2027-07-31T22:00:00Z'])->save();
        }
        Carbon::setTestNow('2027-08-01T10:00:00Z');
        foreach ([1, 2] as $run) {
            $this->artisan('ident:membership-terms')->assertSuccessful();
            $this->assertSame(1, Membership::query()->whereIn('account_id', [$this->anna->id, $this->beat->id])->where('status', Membership::CONFIRMED)->count());
            $this->assertSame(1, DB::table('access_notices')->where('kind', 'review_overdue')->count());
        }
    }

    public function test_a_new_list_shows_who_is_missing_and_removes_nobody(): void
    {
        $here = $this->invitedMember('hier');
        $gone = $this->invitedMember('weg');
        $unconfirmed = $this->invitedMember('unklar', ['email_confirmed_at' => null]);
        $edulog = $this->invitedMember('edu', ['edulog_tech_id' => 'tech-1']);
        $this->signIn($this->anna);
        $this->page(self::PAGE, 'school/members-list', fn (AssertableInertia $p) => $p->where('result', null));
        $result = $this->post(self::PAGE, ['addresses' => ['HIER@schule.example ', 'neu@schule.example', 'kaputt', '']])->assertOk()->inertiaProps('result');
        $this->assertSame([1, 1, 1], [$result['matched'], $result['unknown'], $result['invalid']]);
        $this->assertSame([$gone->id], array_column($result['missing'], 'id'));
        $incomparable = array_column($result['incomparable'], 'id');
        $this->assertContains($unconfirmed->id, $incomparable);
        $this->assertContains($edulog->id, $incomparable);
        $this->assertNotContains($here->id, $incomparable);
        $this->assertSame(Membership::CONFIRMED, $this->stateOf($gone));
        // die Liste steht nirgends: weder im Protokoll noch in der Sitzung
        $this->assertStringNotContainsString('neu@schule.example', json_encode([DB::table('security_events')->get(), session()->all()], JSON_THROW_ON_ERROR));

        $this->post(self::PAGE.'/entziehen', ['members' => [$gone->id]])->assertSessionHas('success');
        $this->assertSame(Membership::REJECTED, $this->stateOf($gone));
        $this->post(self::PAGE.'/entziehen', ['members' => [$unconfirmed->id]])->assertSessionHas('error');
        $this->assertSame(Membership::CONFIRMED, $this->stateOf($unconfirmed));
    }

    public function test_more_than_five_need_a_second_person(): void
    {
        $members = array_map(fn (int $i): Membership => $this->invitedMember("p{$i}"), range(1, 8));
        $ids = array_column($members, 'id');
        $confirmed = fn (): int => Membership::query()->whereIn('id', $ids)->where('status', Membership::CONFIRMED)->count();
        $this->signIn($this->anna);
        $this->post(self::PAGE.'/entziehen', ['members' => array_slice($ids, 0, 2)])->assertSessionHas('success');
        $this->assertSame(6, $confirmed());
        // zusammen sechs in 24 Stunden: in kleinen Schritten geht es nicht ohne zweite Person
        $this->post(self::PAGE.'/entziehen', ['members' => array_slice($ids, 2, 4)])->assertSessionHas('success');
        $this->assertSame(6, $confirmed());
        $removal = MembershipRemoval::query()->where('state', MembershipRemoval::REQUESTED)->sole();
        $this->post(self::PAGE.'/entziehen', ['members' => array_slice($ids, 2, 4)])->assertSessionHas('error');   // schon ein Antrag offen
        $this->post(self::PAGE."/{$removal->id}/approve")->assertSessionHas('error');   // nie der eigene
        $this->assertSame(6, $confirmed());

        $this->signIn($this->beat);
        $this->page(self::PAGE, 'school/members-list', fn (AssertableInertia $p) => $p->has('open', 1)->has('open.0.people', 4)->where('open.0.own', false));
        $this->post(self::PAGE."/{$removal->id}/approve")->assertSessionHas('success');
        $this->assertSame(2, $confirmed());
        $this->assertSame([MembershipRemoval::DONE, [], 4], array_values($removal->refresh()->only(['state', 'membership_ids', 'people'])));
        $this->post(self::PAGE."/{$removal->id}/approve")->assertSessionHas('error');
    }

    public function test_requests_can_be_withdrawn_lapse_and_disappear(): void
    {
        $ids = array_map(fn (int $i): string => (string) $this->invitedMember("p{$i}")->id, range(1, 6));
        $this->signIn($this->anna);
        $this->post(self::PAGE.'/entziehen', ['members' => $ids]);
        $first = MembershipRemoval::query()->sole();
        $this->post(self::PAGE."/{$first->id}/reject")->assertSessionHas('success');
        $this->assertSame([MembershipRemoval::REJECTED, []], [$first->refresh()->state, $first->membership_ids]);
        $this->post(self::PAGE.'/entziehen', ['members' => $ids]);
        $this->travel(15)->days();
        $this->assertSame(['expired' => 1, 'deleted' => 0], app(ListComparison::class)->maintain());
        $this->travel(31)->days();
        $this->assertSame(['expired' => 0, 'deleted' => 2], app(ListComparison::class)->maintain());
        $this->assertSame(6, Membership::query()->whereIn('id', $ids)->where('status', Membership::CONFIRMED)->count());
    }

    public function test_own_and_foreign_memberships_are_refused(): void
    {
        $own = Membership::query()->where('account_id', $this->anna->id)->sole();
        $this->anna->forceFill(['email' => 'anna@schule.example', 'email_confirmed_at' => now()])->save();
        $foreign = Membership::query()->where('account_id', $this->staff('fremd', 'Franz Fremd', $this->schuleB)->id)->sole();
        $this->signIn($this->anna);
        foreach ([$own, $foreign] as $member) {
            $this->post(self::PAGE.'/entziehen', ['members' => [$member->id]])->assertSessionHas('error');
            $this->assertSame(Membership::CONFIRMED, $this->stateOf($member));
        }
        $this->assertSame(0, MembershipRemoval::query()->count());
    }
}
