<?php

namespace Tests\Feature;

use App\Models\EventDelivery;
use App\Models\OutboxEvent;
use App\Outbox\Outbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Endgültig gescheiterte Lösch- und Entzugsereignisse dem Betrieb melden (#88, Plan S3 K7): nur Art, Modul, Anzahl und
 * Zeitpunkt, keine Kennung, keine Konto- und keine Ereignis-ID.
 */
final class UndeliveredEventsReportTest extends TestCase
{
    use RefreshDatabase;

    private string $userId = '';

    /** Glossary antwortet mit 500, bis die Ursache behoben ist. */
    private bool $glossaryBroken = true;

    protected function setUp(): void
    {
        parent::setUp();
        // ohne Wiederholungen: der erste Fehlversuch ist endgültig
        config(['ident.events.source' => 'https://ident.example', 'ident.events.retry_delays' => []]);
        Http::fake(fn (Request $request) => Http::response('', $this->glossaryBroken && str_contains($request->url(), 'glossary') ? 500 : 204));
        $this->connectModule('glossary', events: ['ident.user.deleted', 'ident.user.updated']);
        $this->connectModule('codex', events: ['ident.user.deleted']);
        $this->userId = (string) Str::uuid7();
    }

    private function record(string $type): void
    {
        app(Outbox::class)->record($type, ['user_id' => $this->userId, 'subject' => 'z-geheim-88'], $this->userId);
    }

    /** @param  array<string, mixed>  $context */
    private function withoutPersonalData(array $context): bool
    {
        $text = (string) json_encode($context);

        return array_keys($context) === ['type', 'module', 'count', 'since']
            && ! str_contains($text, 'z-geheim-88') && ! str_contains($text, $this->userId);
    }

    public function test_reports_failed_deletion_per_module_without_personal_data(): void
    {
        $this->record('ident.user.deleted');
        $this->record('ident.user.deleted');
        $this->record('ident.user.updated');   // gescheitert, aber keine Lösch- oder Entzugsart
        $this->assertSame(3, EventDelivery::query()->where('status', EventDelivery::FAILED)->count());

        Log::spy();
        $this->artisan('ident:events', ['action' => 'report'])
            ->expectsOutputToContain('ident.user.deleted')
            ->expectsOutputToContain('retry --failed')
            ->assertSuccessful();

        Log::shouldHaveReceived('error')->once()->with('ident.events.undelivered', Mockery::on(fn (array $c) => $this->withoutPersonalData($c)
            && $c['type'] === 'ident.user.deleted' && $c['module'] === 'glossary' && $c['count'] === 2));
    }

    public function test_nothing_to_report(): void
    {
        $this->record('ident.user.updated');
        Log::spy();
        $this->artisan('ident:events', ['action' => 'report'])->expectsOutputToContain('Keine endgültig')->assertSuccessful();
        Log::shouldNotHaveReceived('error');
    }

    public function test_pending_retry_is_not_reported(): void
    {
        config(['ident.events.retry_delays' => [60]]);   // erster Fehlversuch nur vorläufig
        $this->record('ident.user.deleted');
        $this->assertSame(1, EventDelivery::query()->where('status', EventDelivery::PENDING)->count());

        $this->artisan('ident:events', ['action' => 'report'])->expectsOutputToContain('Keine endgültig')->assertSuccessful();
    }

    public function test_prune_does_not_report_event_still_pending_elsewhere(): void
    {
        $this->record('ident.user.deleted');
        // codex wartet noch auf einen Versuch: prune löscht das Ereignis nicht, also keine Meldung «dropped»
        EventDelivery::query()->whereHas('module', fn ($q) => $q->where('module_key', 'codex'))
            ->update(['status' => EventDelivery::PENDING, 'delivered_at' => null]);
        $this->travel(31)->days();

        Log::spy();
        $this->artisan('ident:events', ['action' => 'prune'])->assertSuccessful();

        Log::shouldNotHaveReceived('critical');
        $this->assertSame(1, OutboxEvent::query()->count());
    }

    public function test_retry_clears_the_report(): void
    {
        $this->record('ident.user.deleted');
        $this->glossaryBroken = false;   // Ursache behoben
        $this->artisan('ident:events', ['action' => 'retry', '--failed' => true, '--operator' => 'mk'])->assertSuccessful();

        $this->artisan('ident:events', ['action' => 'report'])->expectsOutputToContain('Keine endgültig')->assertSuccessful();
    }

    public function test_prune_reports_dropped_deletion_before_it_disappears(): void
    {
        $this->record('ident.user.deleted');
        $this->travel(31)->days();
        $this->record('ident.user.deleted');   // jung, bleibt

        Log::spy();
        $this->artisan('ident:events', ['action' => 'prune'])->assertSuccessful();

        Log::shouldHaveReceived('critical')->once()->with('ident.events.dropped', Mockery::on(fn (array $c) => $this->withoutPersonalData($c)
            && $c['module'] === 'glossary' && $c['count'] === 1));
        $this->assertSame(1, OutboxEvent::query()->count());
    }
}
