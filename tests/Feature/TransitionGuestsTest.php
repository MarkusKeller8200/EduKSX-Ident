<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\AccountAccess;
use App\Access\RoleAssignments;
use App\Access\SendingSchool;
use App\Accounts\AccountStatus;
use App\Claims\TokenRefused;
use App\Instances\ClientBindings;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\Transition;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\FakeIdent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/** Übertritt ohne Zugehörigkeit zur aufnehmenden Schule (#37; KONZEPT-IDENT §3d UT12). Schule A nimmt auf, Schule B gibt ab. Nur erfundene Daten. */
final class TransitionGuestsTest extends TestCase
{
    use PortalFixtures, RefreshDatabase {
        PortalFixtures::setUp as private fixtures;
    }

    private const T = '7b0c1f2e-0000-4000-8000-000000000001';

    private const KLASSE = '7b0c1f2e-0000-4000-8000-0000000000c1';

    private const CLIENT = 'client-registry-a';

    private ConnectedModule $registry;

    private ModuleInstance $instance;

    private Account $guest;

    private const FALL = '7b0c1f2e-0000-4000-8000-0000000000d1';

    protected function setUp(): void
    {
        $this->fixtures();
        config(['ident.transitions.enabled' => true]);
        $this->registry = $this->connectModule('registry', ['sender'], ['ident.access.changed']);
        $this->registry->forceFill(['manifest' => [...$this->registry->manifest, 'access' => [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['pupils.read' => self::ability(['scope_types' => ['organization', 'transition', 'sending_organization', 'transition_class', 'transition_case'], 'label' => 'Klasse im Übertritt lesen'])],
            'roles' => ['sender' => ['pupils.read']],
            'function_roles' => ['transition.teacher' => ['sender'], 'pedagogy.teacher' => ['sender']],
        ]]])->save();
        $this->approve($this->registry);
        $this->instance = $this->installation('registry-a', 'registry', self::CLIENT, $this->schuleA);
        Transition::query()->create(['id' => self::T, 'organization_id' => $this->schuleA->id, 'school_year' => (int) now()->addYear()->format('Y'), 'state' => 'open',
            'sequence' => 1, 'sending_organizations' => [], 'classes' => [self::KLASSE], 'single_cases' => [self::FALL]]);
        $this->guest = $this->staff('gast', 'Gina Gast', $this->schuleB);
    }

    private function approve(ConnectedModule $module): void
    {
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($module));
        $this->assertTrue($register->approve($module, (string) $register->pending($module)[0]->fingerprint, 'test-op'));
    }

    private function installation(string $name, string $module, string $client, Organization $organization): ModuleInstance
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => $module, '--operator' => 'test-op',
            '--scope' => ['ident:accounts.status'], '--organization' => [$organization->name]])->assertSuccessful();
        $instance = ModuleInstance::query()->where('name', $name)->sole();
        $instance->forceFill(['oidc_client_id' => $client])->save();
        $bindings = app(ClientBindings::class);
        $bindings->approve($bindings->request($instance, $this->anna, 'SCH-2026-1', 'op-eins'), $this->beat, 'SCH-2026-1', 'op-zwei');

        return $instance;
    }

    private function sender(Account $account, ?SendingSchool $sending, bool $second = false, string $role = 'transition.teacher'): RoleAssignment
    {
        $until = $sending !== null && $sending->organization === null ? SendingSchool::unboundEnd()->toDateTimeImmutable() : new DateTimeImmutable((now()->year + 1).'-07-31T00:00:00Z');

        return app(RoleAssignments::class)->request($this->schuleA, $account, $role, ['transition' => self::T, 'transition_class' => self::KLASSE],
            new DateTimeImmutable('-1 hour'), $until, 'UEB-1', $this->anna, 'SCH-2026-1', 'test-op', $second, $sending);
    }

    private function fromB(bool $second = false): RoleAssignment
    {
        return $this->sender($this->guest, SendingSchool::in($this->schuleB), $second);
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, mixed>|null null = abgewiesen
     */
    private function token(string $subject = 'gast', string $client = self::CLIENT, array $scopes = ['openid']): ?array
    {
        $response = $this->claims(['function' => 'function/preaccesstoken', 'user' => ['id' => $subject], 'application' => ['client_id' => $client], 'scopes' => $scopes])->assertOk();
        if ($response->json('forwardedStatusCode') !== null) {
            $response->assertExactJson(['forwardedStatusCode' => 403, 'forwardedErrorMessage' => TokenRefused::MESSAGE]);

            return null;
        }

        return self::appended($response);
    }

    private function accountStatus(Account $account, bool $withOrganization = true): string
    {
        return app(AccountStatus::class)->resolve($this->instance, FakeIdent::ISSUER,
            [['subject' => (string) $account->subject, ...($withOrganization ? ['organization_id' => (string) $this->schuleA->id] : [])]])[0]['status'];
    }

    /** @param  callable(): mixed  $step */
    private function refused(callable $step, string $needle): void
    {
        try {
            $step();
        } catch (ProblemException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());

            return;
        }
        $this->fail("Nicht abgewiesen: {$needle}");
    }

    public function test_the_assignment_alone_opens_the_registry_and_nothing_else(): void
    {
        $this->assertNull($this->token(), 'ohne Zuweisung');
        $this->fromB();
        $c = $this->token();
        $this->assertNotNull($c);
        $this->assertSame([['id' => $this->schuleA->id, 'name' => $this->schuleA->name]], $c['eduksx_orgs'], 'nie die eigene Schule');
        $this->assertSame(['sender'], array_column($c['eduksx_roles']['modules']['registry'], 'role'));
        $this->assertSame($this->schuleA->id, $c['eduksx_roles']['organization_id']);
        $this->assertFalse(Membership::query()->where('account_id', $this->guest->id)->where('organization_id', $this->schuleA->id)->exists());

        // nie zur Wahl: eine Anwendung ohne feste Schule stellt kein Token aus, auch nicht auf Wunsch
        $this->registry->forceFill(['oidc_client_id' => 'client-registry-frei'])->save();
        $this->assertNull($this->token(client: 'client-registry-frei'));
        $this->assertNull($this->token(client: 'client-registry-frei', scopes: ['urn:eduksx:org:'.$this->schuleA->id]));
    }

    public function test_the_role_never_counts_in_another_module(): void
    {
        $access = self::access();
        $access['abilities']['terms.read']['scope_types'][] = 'transition';
        $access['abilities']['terms.read']['scope_types'][] = 'transition_class';
        $access['function_roles']['transition.teacher'] = ['reader'];
        $this->approveAccess($access);
        $this->installation('glossary-a', 'glossary', 'client-glossary-a', $this->schuleA);
        $member = $this->staff('beides', 'Bea Beides', $this->schuleA);
        $this->sender($member, null);
        $this->fromB();
        $this->assertNull($this->token(client: 'client-glossary-a'));
        $this->assertNull($this->token('beides', 'client-glossary-a'), 'auch nicht für eine Person der Schule');
        $this->assertNotNull($this->token('beides'));
    }

    public function test_the_single_case_stands_in_the_token_of_the_registry_only(): void
    {
        $access = self::access();
        $access['abilities']['terms.read']['scope_types'] = ['organization', 'transition', 'transition_class', 'transition_case'];
        $access['function_roles']['transition.teacher'] = ['reader'];
        $this->approveAccess($access);
        $this->installation('glossary-a', 'glossary', 'client-glossary-a', $this->schuleA);
        $member = $this->staff('beides', 'Bea Beides', $this->schuleA);
        app(RoleAssignments::class)->request($this->schuleA, $member, 'transition.teacher', ['transition' => self::T, 'transition_case' => self::FALL],
            new DateTimeImmutable('-1 hour'), new DateTimeImmutable((now()->year + 1).'-07-31T00:00:00Z'), 'UEB-1', $this->anna, 'SCH-2026-1', 'test-op', false, null);

        $roles = $this->token('beides')['eduksx_roles']['modules']['registry'] ?? [];
        $this->assertSame(['sender'], array_column($roles, 'role'));
        $this->assertStringContainsString(self::FALL, (string) json_encode($roles));
        $this->assertStringNotContainsString('transition_class', (string) json_encode($roles), 'nie die ganze Klasse');
        $this->assertNull($this->token('beides', 'client-glossary-a'), 'andere Module nennen den Schulwechsel nie');
    }

    public function test_only_transition_roles_and_only_while_they_hold(): void
    {
        $assignment = $this->fromB();
        // eine andere Rolle ohne Zugehörigkeit zählt nie, auch wenn es sie aus einem Fehler gäbe
        $this->install($this->guest, 'pedagogy.teacher');
        $this->assertCount(1, $this->token()['eduksx_roles']['modules']['registry'] ?? []);

        app(AccountAccess::class)->lock($this->guest, 'locked');
        $this->assertNull($this->token());
        app(AccountAccess::class)->unlock($this->guest, 'locked');
        $this->assertNotNull($this->token());

        config(['ident.transitions.enabled' => false]);
        $this->assertNull($this->token());
        config(['ident.transitions.enabled' => true]);

        $this->travelTo(Carbon::parse((string) $assignment->valid_until));
        $this->assertNull($this->token(), 'abgelaufen');
    }

    public function test_leaving_the_sending_school_ends_it_at_once(): void
    {
        $assignment = $this->fromB();
        $requested = $this->fromB(second: true);
        $other = $this->staff('andere', 'Ada Andere', $this->schuleB);
        $stays = $this->sender($other, SendingSchool::notInIdent());
        $membership = Membership::query()->where('account_id', $this->guest->id)->sole();
        app(Memberships::class)->revoke($membership, null);
        $this->assertSame([RoleAssignment::REVOKED, RoleAssignment::REJECTED], [$assignment->refresh()->state, $requested->refresh()->state]);
        $this->assertDatabaseHas('access_changes', ['organization_id' => $this->schuleA->id, 'module' => 'registry', 'effect' => 'revoked', 'ref' => strtolower($assignment->id)]);
        $this->assertNull($this->token());

        app(Memberships::class)->revoke(Membership::query()->where('account_id', $other->id)->sole(), null);
        $this->assertSame(RoleAssignment::ACTIVE, $stays->refresh()->state, 'Ident führt die abgebende Schule nicht');
    }

    public function test_every_renewal_checks_the_sending_school(): void
    {
        $this->fromB();
        // am Ablauf vorbei: Die Ausstellung prüft selbst
        Membership::query()->where('account_id', $this->guest->id)->update(['status' => Membership::REJECTED]);
        $this->assertNull($this->token());
        $this->assertSame(AccountStatus::REMOVED, $this->accountStatus($this->guest));
    }

    public function test_a_declined_proposal_of_the_receiving_school_leaves_the_role(): void
    {
        $assignment = $this->fromB();
        $proposal = Membership::query()->create(['account_id' => $this->guest->id, 'organization_id' => $this->schuleA->id, 'status' => Membership::PROPOSED, 'org_role' => 'member', 'source' => 'edulog']);
        app(Memberships::class)->discard($proposal, $this->anna);
        $this->assertSame(RoleAssignment::ACTIVE, $assignment->refresh()->state);
        $this->assertNotNull($this->token());
    }

    public function test_a_member_of_both_schools_loses_it_with_the_sending_school(): void
    {
        $both = $this->staff('beide', 'Bo Beide', $this->schuleA, $this->schuleB);
        $assignment = $this->sender($both, SendingSchool::in($this->schuleB));
        $this->assertNotNull($this->token('beide'));
        // wie eine ältere Version, die den Austritt nicht weitergibt
        Membership::query()->where('account_id', $both->id)->where('organization_id', $this->schuleB->id)->update(['status' => Membership::REJECTED]);
        $this->assertNull($this->token('beide'));
        app(RoleAssignments::class)->purge();
        $this->assertSame(RoleAssignment::REVOKED, $assignment->refresh()->state, 'lebt bei einer Wiederaufnahme nicht auf');

    }

    public function test_staff_may_also_be_a_parent_but_parents_and_pupils_never_receive_it(): void
    {
        $refused = 'nie für Lernende oder Eltern';
        $both = $this->staff('beide', 'Bo Beide', $this->schuleA, $this->schuleB);
        foreach ([$this->schuleA, $this->schuleB] as $school) {
            $parent = $this->install($both, 'parent.guardian', $school);
            $this->refused(fn () => $this->sender($both, null), $refused);
            $this->refused(fn () => $this->sender($both, SendingSchool::in($this->schuleB)), $refused);
            $this->refused(fn () => $this->sender($both, SendingSchool::notInIdent()), $refused);
            $parent->delete();
        }

        // Lehrperson der aufnehmenden Schule, zugleich Elternteil
        $this->install($both, 'parent.guardian', $this->schuleB);
        $teacher = $this->install($both, 'pedagogy.teacher', $this->schuleA);
        $this->assertSame(RoleAssignment::ACTIVE, $this->sender($both, null)->state);
        $teacher->forceFill(['state' => RoleAssignment::SUSPENDED])->save();
        $this->refused(fn () => $this->sender($both, null), $refused);
        $teacher->delete();

        // Lehrperson der abgebenden Schule: zählt nur, wenn die Vergabe diese Schule nennt
        $this->install($both, 'pedagogy.teacher', $this->schuleB);
        $this->refused(fn () => $this->sender($both, null), $refused);
        $this->assertSame(RoleAssignment::ACTIVE, $this->sender($both, SendingSchool::in($this->schuleB))->state);

        // Lernende nie, auch nicht mit einer weiteren Rolle; geprüft auch bei der Genehmigung
        $waiting = $this->sender($both, SendingSchool::in($this->schuleB), second: true);
        $this->install($both, 'pupil.student', $this->schuleA);
        $this->refused(fn () => $this->sender($both, SendingSchool::in($this->schuleB)), $refused);
        $this->refused(fn () => app(RoleAssignments::class)->approve($waiting, $this->beat, 'SCH-2026-1', 'test-op'), $refused);
    }

    public function test_a_proposed_person_never_shows_the_role_in_the_list(): void
    {
        $this->fromB();
        $this->fromB(second: true);
        $membership = Membership::query()->create(['account_id' => $this->guest->id, 'organization_id' => $this->schuleA->id, 'status' => Membership::PROPOSED, 'org_role' => 'member', 'source' => 'edulog']);
        $this->signIn($this->anna);
        $this->page('/portal/schule/personen', 'school/people', fn (AssertableInertia $page) => $page->has('people', 3)->where('people.0.name', 'Gina Gast')->where('people.0.roles', []));
        $this->page('/portal/schule/personen?rolle=transition.teacher', 'school/people', fn (AssertableInertia $page) => $page->has('people', 0));
        $this->page("/portal/schule/personen/{$membership->id}", 'school/person', fn (AssertableInertia $page) => $page->where('assignments', [])->where('past', []));
        $this->page('/portal/schule/antraege', 'school/requests', fn (AssertableInertia $page) => $page->where('requests.0.membership', null)->where('requests.0.sending', 'Schule Rollen B'));
    }

    public function test_who_may_receive_it(): void
    {
        $this->refused(fn () => $this->sender($this->guest, null), 'Ohne Angabe zur abgebenden Schule');
        $this->refused(fn () => $this->sender($this->guest, SendingSchool::in($this->schuleA)), 'nicht dieselbe');
        $stranger = $this->staff('fremd', 'Fred Fremd');
        $this->refused(fn () => $this->sender($stranger, SendingSchool::in($this->schuleB)), 'An der abgebenden Schule');
        $this->refused(fn () => $this->grant($this->guest, 'pedagogy.teacher', $this->anna), 'I14');
        $this->refused(fn () => $this->sender($this->guest, SendingSchool::notInIdent(), role: 'pedagogy.teacher'), 'I14');

        // Lernende und Eltern nie, gleich an welcher Schule; auch nicht, wenn die Rolle erst später dazukommt
        $assignment = $this->fromB();
        $this->assertNotNull($this->token());
        $this->install($this->guest, 'pupil.student', $this->schuleB);
        $this->assertNull($this->token());
        $assignment->delete();
        $this->refused(fn () => $this->fromB(), 'nie für Lernende');
    }

    public function test_the_second_person_can_approve_only_while_the_person_is_there(): void
    {
        $assignment = $this->fromB(second: true);
        $this->assertNull($this->token());
        app(RoleAssignments::class)->approve($assignment, $this->beat, 'SCH-2026-1', 'test-op');
        $this->assertNotNull($this->token());

        $late = $this->fromB(second: true);
        Membership::query()->where('account_id', $this->guest->id)->update(['status' => Membership::REJECTED]);
        $this->refused(fn () => app(RoleAssignments::class)->approve($late, $this->beat, 'SCH-2026-1', 'test-op'), 'An der abgebenden Schule');
    }

    public function test_the_registry_keeps_the_account_until_the_assignment_ends(): void
    {
        $this->assertSame(AccountStatus::REMOVED, $this->accountStatus($this->guest));
        $before = app(AccountStatus::class)->inventory($this->instance);
        $assignment = $this->fromB();
        $this->assertSame(AccountStatus::ACTIVE, $this->accountStatus($this->guest));
        $this->assertSame(AccountStatus::REMOVED, $this->accountStatus($this->guest, false), 'ohne Organisation zählt der Übertritt nie (BA18)');
        app(AccountAccess::class)->lock($this->guest, 'locked');
        $this->assertSame(AccountStatus::REMOVED, $this->accountStatus($this->guest), 'gesperrtes Konto (BA18)');
        app(AccountAccess::class)->unlock($this->guest, 'locked');
        $this->assertSame($before + 1, app(AccountStatus::class)->inventory($this->instance));
        app(RoleAssignments::class)->suspend($assignment, 'SCH-2026-1', 'test-op');
        $this->assertSame(AccountStatus::ACTIVE, $this->accountStatus($this->guest), 'Sperren ändern den Status nicht');
        app(RoleAssignments::class)->revoke($assignment, 'SCH-2026-1', 'test-op');
        $this->assertSame([AccountStatus::REMOVED, AccountStatus::REMOVED], [$this->accountStatus($this->guest), $this->accountStatus($this->guest, false)]);
    }

    public function test_the_school_sees_only_what_it_needs(): void
    {
        $assignment = $this->fromB();
        $unknown = $this->staff('extern', 'Emil Extern');
        $this->sender($unknown, SendingSchool::notInIdent(), second: true);
        $this->signIn($this->anna);
        $this->page('/portal/schule/ueberpruefung', 'school/reviews', function (AssertableInertia $page) use ($assignment): void {
            $guests = collect((array) $page->toArray()['props']['guests'])->keyBy('person');
            $this->assertSame(['Emil Extern', 'Gina Gast'], $guests->keys()->sort()->values()->all());
            $gina = $guests['Gina Gast'];
            $this->assertSame([$assignment->id, 'Abgebende Lehrperson', 'Schule Rollen B', 'active'], [$gina['id'], $gina['label'], $gina['sending'], $gina['state']]);
            $this->assertNull($gina['mark'], 'nur ohne Bindung, zum Vergleich beim Erneuern (UT17)');
            $this->assertStringContainsString('Klasse im Übertritt', $gina['scope']);
            $this->assertEqualsCanonicalizing(['id', 'label', 'mark', 'state', 'scope', 'from', 'until', 'future', 'expired', 'person', 'sending', 'self', 'renew'], array_keys($gina));
            $this->assertNull($guests['Emil Extern']['sending']);
        })->assertDontSee('gast@schule.example');
        $this->page('/portal/schule/antraege', 'school/requests', fn (AssertableInertia $page) => $page->has('requests', 1)->where('requests.0.membership', null)
            ->where('requests.0.transition', true)->where('requests.0.sending', null));
        // nie unter den Personen der Schule, auch nicht als Filter
        $this->page('/portal/schule/personen', 'school/people', fn (AssertableInertia $page) => $page->has('people', 2)
            ->where('roleOptions', fn ($options): bool => ! collect($options)->pluck('value')->contains('transition.teacher')));

        $this->post("/portal/schule/zuweisungen/{$assignment->id}/revoke")->assertRedirect();
        $this->assertSame(RoleAssignment::REVOKED, $assignment->refresh()->state);
    }

    public function test_the_person_sees_it_in_the_own_area(): void
    {
        $this->fromB();
        $this->flushSession();
        $this->login('gast')->assertRedirect(route('portal.home'));
        $this->page('/portal', 'home', fn (AssertableInertia $page) => $page->has('memberships', 1)->where('memberships.0.organization', 'Schule Rollen B')
            ->has('transitions', 1)->where('transitions.0.organization', 'Schule Rollen A')->where('transitions.0.label', 'Abgebende Lehrperson')
            ->where('transitions.0.until', fn (?string $until): bool => $until !== null));
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id])->assertSessionHas('error');
    }

    public function test_the_command_asks_for_the_sending_school(): void
    {
        $options = ['action' => 'request', '--org' => $this->schuleA->id, '--account' => $this->guest->id, '--role' => 'transition.teacher', '--scope' => ['transition:'.self::T],
            '--until' => (now()->year + 1).'-07-31T00:00:00Z', '--basis' => 'UEB-1', '--requested-by' => $this->anna->id, '--order' => 'SCH-2026-1', '--operator' => 'test-op'];
        $this->artisan('ident:assign', $options)->expectsOutputToContain('Ohne Angabe zur abgebenden Schule')->assertFailed();
        $this->artisan('ident:assign', [...$options, '--sending-org' => $this->schuleB->id])->assertSuccessful();
        $this->assertSame($this->schuleB->id, RoleAssignment::query()->where('account_id', $this->guest->id)->sole()->sending_organization_id);
        $this->artisan('ident:assign', [...$options, '--sending-org' => 'none'])->expectsOutputToContain('90 Tage')->assertFailed();   // UT17
        $this->artisan('ident:assign', [...$options, '--sending-org' => 'none', '--until' => SendingSchool::unboundEnd()->format('Y-m-d\TH:i:s\Z')])->assertSuccessful();
        $logged = DB::table(SecurityLog::table())->where('action', 'ident.assignment.request')->get();
        $this->assertCount(2, $logged);
        $this->assertStringNotContainsString((string) $this->schuleB->id, $logged->toJson(), 'die abgebende Schule steht nie im Protokoll (UT14)');
    }
}
