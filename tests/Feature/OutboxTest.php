<?php

namespace Tests\Feature;

use App\Models\EventDelivery;
use App\Models\OutboxEvent;
use App\Outbox\Deliverer;
use App\Outbox\DeliverEvent;
use App\Outbox\Outbox;
use EduKSX\Core\Events\Signer;
use EduKSX\Core\Fetch\SafeFetch;
use EduKSX\Core\Spec\InvalidSchemaData;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** Ausgangswarteschlange und Zustellung (#9): Signatur, Wiederholung, Abonnements, Rollback, erneut zustellen. */
final class OutboxTest extends TestCase
{
    use RefreshDatabase;

    /** Antwortstatus der Empfänger je Host; fehlt der Host, antwortet er mit 204. */
    private array $status = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.events.source' => 'https://ident.example']);
        Http::fake(function (Request $request) {
            $code = $this->status[parse_url($request->url(), PHP_URL_HOST)] ?? 204;

            return $code === 0 ? Http::failedConnection() : Http::response('', $code);
        });
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function userDeleted(): array
    {
        $id = (string) Str::uuid7();

        return ['ident.user.deleted', ['user_id' => $id, 'subject' => 'z-'.$id]];
    }

    public function test_delivers_signed_event_to_subscribers_only(): void
    {
        $glossary = $this->connectModule('glossary', events: ['ident.user.deleted']);
        $this->connectModule('codex', events: ['ident.role.changed']);
        $registry = $this->connectModule('registry', events: ['ident.user.deleted']);
        $registry->update(['active' => false]);

        [$type, $data] = $this->userDeleted();
        $event = app(Outbox::class)->record($type, $data, $data['subject']);

        $this->assertNotNull($event);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($glossary, $event) {
            Signer::verify($request->header(Signer::HEADER)[0] ?? null, $request->body(), [$glossary->signing_key]);
            $body = json_decode($request->body());

            return $request->url() === 'https://glossary.example/api/v1/platform-events'
                && Schemas::errors('event', $body) === [] && $body->id === $event->id && $body->source === 'https://ident.example';
        });
        $this->assertSame([EventDelivery::DELIVERED], EventDelivery::query()->pluck('status')->all());
    }

    public function test_retries_with_growing_delay_until_delivered(): void
    {
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        $this->status['glossary.example'] = 503;
        [$type, $data] = $this->userDeleted();
        app(Outbox::class)->record($type, $data);

        $delivery = EventDelivery::query()->sole();
        $this->assertSame([EventDelivery::PENDING, 1, 503, 'http_503'], [$delivery->status, $delivery->attempts, $delivery->last_status, $delivery->last_error]);
        $this->assertEqualsWithDelta(now()->addSeconds(60)->timestamp, $delivery->next_attempt_at?->timestamp, 2);

        $this->artisan('ident:events', ['action' => 'deliver-due'])->expectsOutputToContain('0 fällige')->assertSuccessful();
        $this->status['glossary.example'] = 0;   // nicht erreichbar
        $this->travel(61)->seconds();
        $this->artisan('ident:events', ['action' => 'deliver-due'])->expectsOutputToContain('1 fällige')->assertSuccessful();
        $delivery->refresh();
        $this->assertSame([2, 'connection_failed'], [$delivery->attempts, $delivery->last_error]);
        $this->assertEqualsWithDelta(now()->addSeconds(300)->timestamp, $delivery->next_attempt_at?->timestamp, 2);

        $this->status['glossary.example'] = 204;
        $this->travel(301)->seconds();
        $this->artisan('ident:events', ['action' => 'deliver-due'])->assertSuccessful();
        $this->assertSame(EventDelivery::DELIVERED, $delivery->refresh()->status);
        $this->assertNull($delivery->last_error);
    }

    public function test_an_internal_address_receives_nothing(): void
    {
        SafeFetch::resolveUsing(fn (string $host): array => ['10.0.0.5']);
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        [$type, $data] = $this->userDeleted();
        app(Outbox::class)->record($type, $data);

        $delivery = EventDelivery::query()->sole();
        $this->assertSame([EventDelivery::PENDING, 1, 'address_rejected'], [$delivery->status, $delivery->attempts, $delivery->last_error]);
        Http::assertNothingSent();
    }

    public function test_fails_after_last_attempt_and_can_be_retried(): void
    {
        config(['ident.events.retry_delays' => [60]]);
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        $this->status['glossary.example'] = 500;
        [$type, $data] = $this->userDeleted();
        app(Outbox::class)->record($type, $data);
        $this->travel(61)->seconds();
        $this->artisan('ident:events', ['action' => 'deliver-due'])->assertSuccessful();
        $delivery = EventDelivery::query()->sole();
        $this->assertSame([EventDelivery::FAILED, 2], [$delivery->status, $delivery->attempts]);

        $this->artisan('ident:events', ['action' => 'list', '--failed' => true])->expectsOutputToContain('http_500')->assertSuccessful();
        $this->artisan('ident:events', ['action' => 'retry'])->expectsOutputToContain('--failed')->assertFailed();
        $this->status['glossary.example'] = 204;
        $this->artisan('ident:events', ['action' => 'retry', '--failed' => true])->expectsOutputToContain('1 Zustellung')->assertSuccessful();
        $this->assertSame(EventDelivery::DELIVERED, $delivery->refresh()->status);
        $this->artisan('ident:events', ['action' => 'retry', 'delivery' => $delivery->id])->expectsOutputToContain('Keine offene')->assertFailed();
    }

    public function test_rollback_leaves_no_event(): void
    {
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        [$type, $data] = $this->userDeleted();
        try {
            DB::transaction(function () use ($type, $data) {
                app(Outbox::class)->record($type, $data);
                throw new RuntimeException('Änderung scheitert');
            });
        } catch (RuntimeException) {
            // erwartet
        }
        $this->assertSame(0, OutboxEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_only_module_filter_and_no_subscribers(): void
    {
        $this->connectModule('glossary', events: ['ident.role.changed']);
        $this->connectModule('codex', events: ['ident.role.changed']);
        $user = (string) Str::uuid7();
        app(Outbox::class)->record('ident.role.changed', ['user_id' => $user, 'module' => 'codex', 'roles' => ['reader']], null, 'codex');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://codex.example/'));

        $this->assertNull(app(Outbox::class)->record('ident.organization.created', ['organization_id' => $user]));
        $this->assertSame(1, OutboxEvent::query()->count());
    }

    public function test_rejects_events_with_personal_values(): void
    {
        $this->expectException(InvalidSchemaData::class);
        app(Outbox::class)->record('ident.user.deleted', ['user_id' => (string) Str::uuid7(), 'subject' => 'z-1', 'email' => 'a@schule.example']);
    }

    public function test_key_rotation_signs_with_both_keys_and_inactive_module_fails(): void
    {
        $module = $this->connectModule('glossary', events: ['ident.user.deleted']);
        $module->update(['signing_key_previous' => str_repeat('p', 40)]);
        [$type, $data] = $this->userDeleted();
        app(Outbox::class)->record($type, $data);
        Http::assertSent(fn (Request $r) => substr_count($r->header(Signer::HEADER)[0] ?? '', 'v1=') === 2);

        // Modul nach dem Speichern deaktiviert: Zustellung endet als fehlgeschlagen
        $this->status['glossary.example'] = 500;
        app(Outbox::class)->record(...$this->userDeleted());
        $module->update(['active' => false]);
        $this->travel(61)->seconds();
        $this->artisan('ident:events', ['action' => 'deliver-due'])->assertSuccessful();
        $this->assertSame('module_inactive', EventDelivery::query()->where('status', EventDelivery::FAILED)->sole()->last_error);
    }

    public function test_duplicate_job_does_not_deliver_twice_and_errors_count_as_attempt(): void
    {
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        app(Outbox::class)->record(...$this->userDeleted());
        $delivery = EventDelivery::query()->sole();
        (new DeliverEvent($delivery->id, 0))->handle(app(Deliverer::class));   // veralteter Auftrag
        Http::assertSentCount(1);
        $this->assertSame(1, $delivery->refresh()->attempts);

        // unerwarteter Fehler (Modul ohne gültigen Schlüssel): zählt als Fehlversuch statt hängen zu bleiben
        $broken = $this->connectModule('codex', events: ['ident.user.deleted']);
        $broken->forceFill(['signing_key' => 'kurz'])->save();
        app(Outbox::class)->record(...$this->userDeleted());
        $failed = EventDelivery::query()->where('module_id', $broken->id)->sole();
        $this->assertSame([EventDelivery::PENDING, 1, 'internal_error'], [$failed->status, $failed->attempts, $failed->last_error]);
    }

    public function test_prune_keeps_pending_and_recent(): void
    {
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        app(Outbox::class)->record(...$this->userDeleted());   // zugestellt
        $this->status['glossary.example'] = 500;
        app(Outbox::class)->record(...$this->userDeleted());   // offen
        $this->travel(31)->days();
        app(Outbox::class)->record(...$this->userDeleted());   // jung

        $this->artisan('ident:events', ['action' => 'prune'])->expectsOutputToContain('1 Ereignis')->assertSuccessful();
        $this->assertSame(2, OutboxEvent::query()->count());
        $this->artisan('ident:events', ['action' => 'nix'])->assertFailed();
    }
}
