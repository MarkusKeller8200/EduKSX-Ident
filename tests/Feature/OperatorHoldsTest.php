<?php

namespace Tests\Feature;

use App\Audit\OperatorLog;
use App\Models\Organization;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Halt auf dem Sicherheitsprotokoll von Ident mit zweiter Betreiberperson (#96, KONZEPT-ROLLEN §8a HI11). Nur
 * erfundene Kürzel und Geschäftsnummern.
 */
final class OperatorHoldsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $schule;

    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->schule = Organization::query()->create(['name' => 'Schule Halt']);
        // Einträge von zwei Betreiberpersonen zur Schule
        OperatorLog::record('op-a', 'membership.confirmed', (string) $this->schule->id, ['membership' => 'm-1']);
        OperatorLog::record('op-a', 'roles.changed', (string) $this->schule->id, ['membership' => 'm-1']);
        OperatorLog::record('op-x', 'membership.revoked', (string) $this->schule->id, ['membership' => 'm-2']);
        $this->events = DB::table(SecurityLog::table())->where('organization_id', $this->schule->id)->orderBy('id')->pluck('event_id')->all();
    }

    private function place(string $operator, array $events, array $extra = []): string
    {
        $this->artisan('ident:hold', ['action' => 'place', '--organization' => 'Schule Halt', '--case' => 'ISV-2026-014',
            '--kind' => 'incident', '--review-on' => now()->addMonths(3)->toDateString(), '--event' => $events,
            '--operator' => $operator] + $extra)->assertSuccessful();

        return (string) DB::table(SecurityHolds::REQUESTS)->where('state', 'open')->latest('created_at')->value('id');
    }

    public function test_second_operator_confirms_and_same_operator_is_refused(): void
    {
        $request = $this->place('op-b', [$this->events[2]]);

        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'OP-B'])
            ->expectsOutputToContain('zweite Betreiberperson')->assertFailed();
        $this->assertSame([], SecurityHolds::open((string) $this->schule->id));

        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-c'])
            ->expectsOutputToContain('gesetzt')->assertSuccessful();
        $holds = SecurityHolds::open((string) $this->schule->id);
        $this->assertCount(1, $holds);
        $this->assertSame(1, $holds[0]['entries']);

        $log = DB::table(SecurityLog::table())->where('action', 'like', 'ident.hold_%')->orderBy('id')->get();
        $this->assertSame(['ident.hold_requested', 'ident.hold_confirmed', 'ident.hold_confirmed'], $log->pluck('action')->all());
        $this->assertStringNotContainsString('ISV-2026-014', $log->toJson(), 'keine Geschäftsnummer im Protokoll');
        $this->assertNull(DB::table(SecurityHolds::REQUESTS)->where('id', $request)->value('payload'), 'Angaben nur, solange offen');
    }

    public function test_operator_covered_by_the_selection_neither_requests_nor_confirms(): void
    {
        $this->artisan('ident:hold', ['action' => 'place', '--organization' => 'Schule Halt', '--case' => 'ISV-2026-015',
            '--kind' => 'request', '--review-on' => now()->addMonth()->toDateString(), '--event' => [$this->events[0]],
            '--operator' => 'op-a'])->expectsOutputToContain('eigene Einträge')->assertFailed();

        $request = $this->place('op-b', [$this->events[0], $this->events[1]]);
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-a'])
            ->expectsOutputToContain('eigene Einträge')->assertFailed();
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-c'])->assertSuccessful();
    }

    public function test_extend_and_release_need_a_second_operator_too(): void
    {
        $request = $this->place('op-b', [$this->events[2]]);
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-c'])->assertSuccessful();
        $hold = SecurityHolds::open((string) $this->schule->id)[0]['id'];

        $this->artisan('ident:hold', ['action' => 'extend', 'id' => $hold, '--organization' => 'Schule Halt',
            '--review-on' => now()->addMonths(6)->toDateString(), '--operator' => 'op-c'])->assertSuccessful();
        $extend = (string) DB::table(SecurityHolds::REQUESTS)->where('state', 'open')->value('id');
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $extend, '--operator' => 'op-c'])->assertFailed();
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $extend, '--operator' => 'op-b'])->assertSuccessful();
        $this->assertSame(now()->addMonths(6)->toDateString(), SecurityHolds::open((string) $this->schule->id)[0]['review_on']);

        $this->artisan('ident:hold', ['action' => 'release', 'id' => $hold, '--organization' => 'Schule Halt', '--operator' => 'op-b'])->assertSuccessful();
        $release = (string) DB::table(SecurityHolds::REQUESTS)->where('state', 'open')->value('id');
        $this->artisan('ident:hold', ['action' => 'reject', 'id' => $release, '--operator' => 'op-b'])->assertSuccessful();
        $this->assertCount(1, SecurityHolds::open((string) $this->schule->id), 'zurückgezogen: Halt läuft weiter');
    }

    public function test_invalid_requests_are_refused(): void
    {
        $base = ['action' => 'place', '--organization' => 'Schule Halt', '--kind' => 'incident',
            '--review-on' => now()->addMonth()->toDateString(), '--operator' => 'op-b'];
        $this->artisan('ident:hold', $base + ['--case' => 'Lara Muster', '--event' => [$this->events[2]]])->assertFailed();
        $this->artisan('ident:hold', $base + ['--case' => 'ISV-1'])->expectsOutputToContain('Auswahl fehlt')->assertFailed();
        $this->artisan('ident:hold', $base + ['--case' => 'ISV-1', '--event' => [(string) str()->uuid()]])
            ->expectsOutputToContain('keinen Eintrag')->assertFailed();
        $this->assertSame(0, DB::table(SecurityHolds::REQUESTS)->count());
    }

    public function test_entries_list_shows_event_ids_and_is_logged(): void
    {
        $this->artisan('ident:hold', ['action' => 'entries', '--organization' => 'Schule Halt', '--operator' => 'op-b'])
            ->expectsOutputToContain($this->events[2])->assertSuccessful();
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'ident.hold_entries_viewed')->count());
    }

    public function test_own_initiative_reminds_to_notify_the_school(): void
    {
        $request = $this->place('op-b', [$this->events[2]], ['--own-initiative' => true]);
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-c'])
            ->expectsOutputToContain('Schule benachrichtigen')->assertSuccessful();
    }

    public function test_held_entries_outlive_their_retention(): void
    {
        $ids = DB::table(SecurityLog::table())->whereIn('event_id', $this->events)->orderBy('id')->pluck('id')->all();
        $request = $this->place('op-b', [$this->events[2]]);
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-c'])->assertSuccessful();

        $this->travel(400)->days();
        SecurityRetention::run();

        // ohne Halt nach der Frist geleert (die Hülle am Anfang der Kette kann danach ganz wegfallen)
        $this->assertFalse(DB::table(SecurityLog::table())->where('id', $ids[0])->whereNull('erased_at')->exists());
        $this->assertTrue(DB::table(SecurityLog::table())->where('id', $ids[2])->whereNull('erased_at')->exists(), 'unter Halt erhalten');
        // Anträge zum laufenden Halt gehören zur Kategorie «holds» und bleiben, solange er läuft (DB-E25)
        $this->assertSame('holds', SecurityRetention::category('ident.hold_requested'));
        $this->assertTrue(DB::table(SecurityLog::table())->where('action', 'ident.hold_requested')->whereNull('erased_at')->exists());
    }

    public function test_covered_operator_cannot_reject_but_requester_can_withdraw(): void
    {
        $request = $this->place('op-b', [$this->events[0]]);
        $this->artisan('ident:hold', ['action' => 'reject', 'id' => $request, '--operator' => 'op-a'])
            ->expectsOutputToContain('eigene Einträge')->assertFailed();
        $this->assertSame('open', DB::table(SecurityHolds::REQUESTS)->where('id', $request)->value('state'));

        $this->artisan('ident:hold', ['action' => 'reject', 'id' => $request, '--operator' => 'op-b'])->assertSuccessful();
        $this->assertSame('rejected', DB::table(SecurityHolds::REQUESTS)->where('id', $request)->value('state'));
    }

    public function test_review_date_must_be_in_the_coming_year(): void
    {
        $base = ['action' => 'place', '--organization' => 'Schule Halt', '--case' => 'ISV-2026-016', '--kind' => 'incident',
            '--event' => [$this->events[2]], '--operator' => 'op-b'];
        $this->artisan('ident:hold', $base + ['--review-on' => now()->toDateString()])
            ->expectsOutputToContain('höchstens ein Jahr')->assertFailed();
        $this->artisan('ident:hold', $base + ['--review-on' => now()->addYear()->addDay()->toDateString()])
            ->expectsOutputToContain('höchstens ein Jahr')->assertFailed();
        $this->assertSame(0, DB::table(SecurityHolds::REQUESTS)->count());
    }

    public function test_overdue_hold_is_reported_to_operations(): void
    {
        $request = $this->place('op-b', [$this->events[2]]);
        $this->artisan('ident:hold', ['action' => 'confirm', 'id' => $request, '--operator' => 'op-c'])->assertSuccessful();
        Log::spy();

        $this->travel(130)->days();
        $this->assertSame(1, SecurityHolds::escalate());

        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'ident.security_hold.overdue'
            && $context['organization'] === (string) $this->schule->id && ! str_contains((string) json_encode($context), 'ISV'))->once();
    }
}
