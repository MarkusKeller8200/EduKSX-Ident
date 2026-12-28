<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\RoleAssignments;
use App\Access\Transitions;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\ModuleInstance;
use App\Models\RoleAssignment;
use App\Models\Transition;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Übertritt (#37; KONZEPT-IDENT §3d UT2, UT3, UT7, UT8, UT11, IA11). Nur erfundene Daten. */
final class TransitionsTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private fixtures;
    }

    private const T = '7b0c1f2e-0000-4000-8000-000000000001';

    private const GEMEINDE = '7b0c1f2e-0000-4000-8000-0000000000a1';

    private const KLASSE_1 = '7b0c1f2e-0000-4000-8000-0000000000c1';

    private const KLASSE_2 = '7b0c1f2e-0000-4000-8000-0000000000c2';

    private const FALL = '7b0c1f2e-0000-4000-8000-0000000000f1';

    private string $token;

    private Account $by;

    protected function setUp(): void
    {
        $this->fixtures();
        $this->travelTo(Carbon::parse('2027-02-01T10:00:00Z'));
        config(['ident.transitions.enabled' => true]);
        $registry = $this->connectModule('registry', ['sender'], ['ident.access.changed']);
        $registry->forceFill(['manifest' => [...$registry->manifest, 'access' => [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['pupils.read' => self::ability(['scope_types' => ['transition', 'sending_organization', 'transition_class'], 'label' => 'Klasse im Übertritt lesen'])],
            'roles' => ['sender' => ['pupils.read']],
            'function_roles' => ['transition.teacher' => ['sender']],
        ]]])->save();
        $register = app(AccessRegister::class);
        $this->assertSame([], $register->record($registry));
        $this->assertTrue($register->approve($registry, (string) $register->pending($registry)[0]->fingerprint, 'test-op'));
        $this->token = $this->registryToken('registry-a', 'registry', $this->schuleA->name);
        $this->by = $this->person('by', $this->schuleA);
    }

    private function registryToken(string $name, string $module, string $organization, string $scope = 'ident:transitions.report'): string
    {
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => $module, '--operator' => 'test-op',
            '--scope' => [$scope], '--organization' => [$organization]])->assertSuccessful();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), ModuleInstance::query()->where('name', $name)->sole(), 'test')['plain'];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function body(int $sequence = 1, array $extra = []): array
    {
        return [...['transition_id' => self::T, 'organization_id' => strtolower((string) $this->schuleA->id), 'school_year' => 2027, 'state' => 'open',
            'sequence' => $sequence, 'sending_organizations' => [self::GEMEINDE], 'classes' => [self::KLASSE_1, self::KLASSE_2], 'single_cases' => [self::FALL]], ...$extra];
    }

    /** @param  array<string, mixed>  $extra */
    private function report(int $sequence = 1, array $extra = [], ?string $token = null): TestResponse
    {
        return $this->putJson('/api/v1/transitions/'.self::T, $this->body($sequence, $extra), ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    private function ask(string $id = self::T, ?string $token = null): TestResponse
    {
        return $this->getJson('/api/v1/transitions/'.$id, ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /** @param  array<string, string>|null  $scopes */
    private function teacher(string $subject, ?array $scopes = null, ?string $until = '2027-07-31T22:00:00Z', bool $second = false, string $role = 'transition.teacher'): RoleAssignment
    {
        return app(RoleAssignments::class)->request($this->schuleA, $this->person($subject, $this->schuleA), $role,
            $scopes ?? ['transition' => self::T, 'sending_organization' => self::GEMEINDE, 'transition_class' => self::KLASSE_1],
            new DateTimeImmutable('2027-01-31T00:00:00Z'), $until === null ? null : new DateTimeImmutable($until), 'UEB-2027', $this->by, 'SCH-2027-1', 'test-op', $second);
    }

    /** @param  callable(): mixed  $step */
    private function refused(callable $step, string $needle): void
    {
        try {
            $step();
            $this->fail('nicht abgewiesen');
        } catch (ProblemException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
            foreach ([self::T, self::GEMEINDE, self::KLASSE_1, self::FALL] as $id) {
                $this->assertStringNotContainsString($id, $e->getMessage());
            }
        }
    }

    public function test_takes_over_the_state_and_answers_only_number_and_state(): void
    {
        $response = $this->report()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['transition_id', 'organization_id', 'state', 'sequence', 'generated_at'], array_keys($response->json()));
        $this->assertSame([self::T, 'open', 1], [$response->json('transition_id'), $response->json('state'), $response->json('sequence')]);
        $this->assertSame($response->json(), $this->ask()->assertOk()->json());

        // Wiederholung, auch in anderer Reihenfolge, ändert nichts
        $this->report(1, ['classes' => [self::KLASSE_2, self::KLASSE_1]])->assertOk();
        // Lücken in der Nummer sind erlaubt
        $this->report(5, ['classes' => [self::KLASSE_1]])->assertOk()->assertJsonPath('sequence', 5);
        $this->assertSame([self::KLASSE_1], Transition::query()->sole()->classes);
    }

    public function test_older_or_different_reports_get_409_with_the_state(): void
    {
        $this->report(3)->assertOk();
        $this->report(2)->assertStatus(409)->assertJsonPath('sequence', 3)->assertJsonPath('state', 'open');
        $this->report(3, ['classes' => []])->assertStatus(409)->assertJsonPath('sequence', 3);
        $this->assertCount(2, Transition::query()->sole()->classes);
        $this->report(4, ['school_year' => 2028])->assertUnprocessable();
        $this->assertSame([2027, 3], [Transition::query()->sole()->school_year, Transition::query()->sole()->sequence]);
    }

    public function test_the_school_year_is_limited_only_when_opening(): void
    {
        $refused = function (int $year): void {
            $this->report(1, ['school_year' => $year])->assertUnprocessable()->assertJsonPath('code', 'school_year_out_of_range')->assertDontSee((string) $year);
            $this->assertSame(0, Transition::query()->count());
        };
        ServiceAccountToken::query()->update(['expires_at' => '2029-01-01 00:00:00']);
        $this->travelTo('2027-07-31T21:59:59Z');   // in Zürich noch der 31. Juli
        $refused(2026);
        $refused(2030);
        $refused(2100);
        $this->report()->assertOk();
        $this->travelTo('2027-07-31T22:00:00Z');   // 1. August
        $this->report(2, ['classes' => []])->assertOk();
        $this->report(3, ['state' => 'closed'])->assertOk()->assertJsonPath('state', 'closed');
        Transition::query()->delete();
        $refused(2027);
        $this->travelTo('2027-12-31T22:59:59Z');   // letzter Augenblick 2027 in Zürich
        $refused(2030);
        $this->travelTo('2027-12-31T23:00:00Z');
        $this->report(1, ['school_year' => 2030])->assertOk();
    }

    public function test_closing_is_final_and_ends_every_assignment_at_once(): void
    {
        $this->report()->assertOk();
        $active = $this->teacher('t-1');
        $suspended = app(RoleAssignments::class)->suspend($this->teacher('t-2'), 'SCH-2027-1', 'test-op');
        $requested = $this->teacher('t-3', second: true);
        $other = $this->grant($this->person('t-4', $this->schuleA), 'pedagogy.teacher', $this->by);
        $this->assertSame([RoleAssignment::ACTIVE, RoleAssignment::REQUESTED], [$active->state, $requested->state]);

        $this->report(2, ['state' => 'closed'])->assertOk()->assertJsonPath('state', 'closed');
        $this->assertSame([RoleAssignment::REVOKED, RoleAssignment::REVOKED, RoleAssignment::REJECTED, RoleAssignment::ACTIVE],
            array_map(fn (RoleAssignment $a) => $a->refresh()->state, [$active, $suspended, $requested, $other]));
        $this->assertDatabaseHas('access_changes', ['module' => 'registry', 'kind' => 'assignment', 'effect' => 'revoked', 'ref' => strtolower($active->id)]);

        $this->report(2, ['state' => 'closed'])->assertOk();
        $this->report(3, ['state' => 'open'])->assertStatus(409)->assertJsonPath('state', 'closed');
        $this->report(3, ['state' => 'closed'])->assertStatus(409)->assertJsonPath('sequence', 2);
        $this->refused(fn () => $this->teacher('t-5'), 'abgeschlossen');
        $this->refused(fn () => app(RoleAssignments::class)->approve($requested->refresh(), $this->person('t-6', $this->schuleA), 'SCH-2027-1', 'test-op'), 'nicht möglich');
    }

    public function test_a_dropped_class_or_municipality_ends_only_its_assignments(): void
    {
        $this->report()->assertOk();
        $one = $this->teacher('t-1');
        $two = $this->teacher('t-2', ['transition' => self::T, 'sending_organization' => self::GEMEINDE, 'transition_class' => self::KLASSE_2]);
        $whole = $this->teacher('t-3', ['transition' => self::T]);
        $this->report(2, ['classes' => [self::KLASSE_2]])->assertOk();
        $states = fn (): array => array_map(fn (RoleAssignment $a) => $a->refresh()->state, [$one, $two, $whole]);
        $this->assertSame([RoleAssignment::REVOKED, RoleAssignment::ACTIVE, RoleAssignment::ACTIVE], $states());
        $this->report(3, ['sending_organizations' => [], 'classes' => [self::KLASSE_1, self::KLASSE_2]])->assertOk();
        $this->assertSame([RoleAssignment::REVOKED, RoleAssignment::REVOKED, RoleAssignment::ACTIVE], $states(), 'Beendetes lebt nicht wieder auf');
    }

    public function test_the_first_report_ends_older_assignments_that_run_too_long(): void
    {
        $this->report()->assertOk();
        $late = $this->teacher('t-1');
        $fine = $this->teacher('t-2');
        $late->forceFill(['valid_until' => '2028-07-31T22:00:00Z'])->save();
        Transition::query()->delete();   // wie vor der ersten Meldung
        $this->report()->assertOk();
        $this->assertSame([RoleAssignment::REVOKED, RoleAssignment::ACTIVE], [$late->refresh()->state, $fine->refresh()->state]);
    }

    public function test_assignments_stay_within_the_reported_transition(): void
    {
        $this->refused(fn () => $this->teacher('t-0'), 'nicht gemeldet');
        $this->report()->assertOk();
        $this->refused(fn () => $this->teacher('t-9', ['transition' => strtoupper(self::T)]), 'nicht gemeldet');
        $this->refused(fn () => $this->teacher('t-10', ['transition' => 'uebertritt-2027']), 'nicht gemeldet');
        $this->refused(fn () => $this->teacher('t-1', until: '2027-07-31T22:00:01Z'), '31. Juli 2027');
        $this->refused(fn () => $this->teacher('t-2', until: null), '31. Juli 2027');
        $this->refused(fn () => $this->teacher('t-3', ['transition' => self::T, 'transition_class' => self::FALL]), 'gemeldeten Stand');
        $this->refused(fn () => $this->teacher('t-4', ['transition_class' => self::KLASSE_1]), 'nennt den Übertritt');
        $this->refused(fn () => $this->teacher('t-5', ['organization' => (string) $this->schuleA->id]), 'nennt den Übertritt');
        $this->refused(fn () => $this->teacher('t-6', role: 'pedagogy.teacher'), 'nur für Rollen im Übertritt');
        $foreign = $this->person('t-7', $this->schuleB);
        $this->refused(fn () => $this->grant($foreign, 'transition.teacher', $this->person('by-b', $this->schuleB), ['transition' => self::T], $this->schuleB,
            new DateTimeImmutable('2027-06-01T00:00:00Z')), 'nicht gemeldet');
        $this->assertSame(RoleAssignment::ACTIVE, $this->teacher('t-8')->state);
    }

    public function test_foreign_and_unknown_look_the_same(): void
    {
        $this->report()->assertOk();
        $b = $this->registryToken('registry-b', 'registry', $this->schuleB->name);
        $own = ['organization_id' => strtolower((string) $this->schuleB->id)];
        $bodies = [
            $this->report(2, [], $b)->assertNotFound()->json(),
            $this->report(2, $own, $b)->assertNotFound()->json(),
            $this->report(2, ['organization_id' => self::GEMEINDE], $b)->assertNotFound()->json(),
            $this->ask(self::T, $b)->assertNotFound()->json(),
            $this->ask(self::GEMEINDE, $b)->assertNotFound()->json(),
            $this->ask('kein-uuid', $b)->assertNotFound()->json(),
        ];
        $this->assertCount(1, array_unique(array_map(fn (array $p) => $p['type'].$p['detail'], $bodies)));
        $this->assertSame(1, Transition::query()->sole()->sequence);
    }

    public function test_only_the_registry_with_the_scope_and_when_enabled(): void
    {
        $this->putJson('/api/v1/transitions/'.self::T, $this->body())->assertUnauthorized();
        // Der Scope gehört nur zur Registry (IA11); auch ein von Hand geänderter Eintrag hilft nicht
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => 'glossary-x', '--module' => 'glossary', '--operator' => 'test-op',
            '--scope' => ['ident:transitions.report'], '--organization' => [$this->schuleA->name]])->assertFailed();
        $glossary = $this->registryToken('glossary-a', 'glossary', $this->schuleA->name, 'ident:access.state');
        ModuleInstance::query()->where('name', 'glossary-a')->sole()->serviceAccount->forceFill(['scopes' => ['ident:transitions.report']])->save();
        $this->report(1, [], $glossary)->assertForbidden();
        $this->report(1, [], $this->registryToken('registry-x', 'registry', $this->schuleA->name, 'ident:access.state'))->assertForbidden();
        config(['ident.transitions.enabled' => false]);
        $this->report()->assertStatus(503);
        $this->ask()->assertStatus(503);
        config(['ident.transitions.enabled' => true, 'ident.transitions.per_minute' => 1]);
        $this->report()->assertOk();
        $this->report()->assertTooManyRequests();
        $this->assertSame(1, Transition::query()->count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array
    {
        return [
            'zusätzliches Feld' => [['label' => 'Klasse 6a']],
            'andere Kennung als im Pfad' => [['transition_id' => self::FALL]],
            'Grossbuchstaben' => [['classes' => [strtoupper(self::KLASSE_1)]]],
            'Zeilenende' => [['classes' => [self::KLASSE_1."\n"]]],
            'doppelt' => [['classes' => [self::KLASSE_1, self::KLASSE_1]]],
            'keine Liste' => [['single_cases' => ['x' => self::FALL]]],
            'Name statt Kennung' => [['single_cases' => ['Erika Muster']]],
            'zu viele' => [['sending_organizations' => array_map(fn (int $i) => sprintf('7b0c1f2e-0000-4000-8000-%012d', $i), range(1, 101))]],
            'Zahl als Text' => [['sequence' => '1']],
            'Nummer null' => [['sequence' => 0]],
            'Schuljahr' => [['school_year' => 2019]],
            'Zustand' => [['state' => 'reopened']],
        ];
    }

    /** @param  array<string, mixed>  $extra */
    #[DataProvider('invalid')]
    public function test_rejects_what_the_schema_does_not_allow(array $extra): void
    {
        $response = $this->report(1, $extra)->assertUnprocessable();
        $this->assertStringNotContainsString('7b0c1f2e', (string) $response->json('detail'));
        $this->assertStringNotContainsString('Muster', (string) $response->getContent());
        $this->assertSame(0, Transition::query()->count());
    }

    public function test_missing_field_is_rejected(): void
    {
        $body = $this->body();
        unset($body['single_cases']);
        $this->putJson('/api/v1/transitions/'.self::T, $body, ['Authorization' => 'Bearer '.$this->token])->assertUnprocessable();
    }

    public function test_log_names_the_transition_but_never_a_single_case(): void
    {
        $this->report()->assertOk();
        $this->report(1, ['classes' => []])->assertStatus(409);
        $events = DB::table(SecurityLog::table())->where('action', 'ident.transition_report')->get();
        $this->assertCount(2, $events);
        $all = (string) json_encode($events);
        $this->assertStringContainsString(self::T, $all);
        $this->assertStringContainsString('conflict', $all);
        foreach ([self::FALL, self::KLASSE_1, self::GEMEINDE] as $id) {
            $this->assertStringNotContainsString($id, $all);
        }
        $this->assertArrayNotHasKey('single_cases', Transition::query()->sole()->toArray());
    }

    public function test_state_is_deleted_after_the_deadline(): void
    {
        $this->report()->assertOk();
        $this->teacher('t-1');
        $transitions = app(Transitions::class);
        $this->report(2, ['state' => 'closed'])->assertOk();
        $this->assertSame(0, $transitions->purge(Carbon::parse('2027-07-31T21:59:59Z')), 'nie vor dem 31. Juli: der Abschluss bleibt endgültig');
        $this->assertSame(0, $transitions->purge(Carbon::parse('2028-01-31T00:00:00Z')), 'Zuweisung noch vorhanden');
        $this->assertSame(1, $transitions->purge(Carbon::parse('2028-02-01T10:00:00Z')), '12 Monate nach dem Abschluss');

        $this->report(1, ['state' => 'open'])->assertOk();
        $this->teacher('t-2');
        $this->assertSame(0, $transitions->purge(Carbon::parse('2028-07-31T21:59:59Z')));
        $this->assertSame(1, $transitions->purge(Carbon::parse('2028-07-31T22:00:00Z')), 'nie abgeschlossen: 12 Monate nach dem 31. Juli');

        $this->report(1)->assertOk();
        RoleAssignment::query()->delete();
        $this->assertSame(1, $transitions->purge(Carbon::parse('2027-07-31T22:00:00Z')), 'ohne Zuweisung ab dem 31. Juli');
    }
}
