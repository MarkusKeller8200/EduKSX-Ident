<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Modules\ManifestFetcher;
use App\Modules\ModuleRejected;
use App\Outbox\Outbox;
use App\Zitadel\SignatureVerifier;
use EduKSX\Core\Logging\TraceContext;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** traceparent weitergeben (#51): eingehend übernehmen, in Ereignissen und beim Abruf des Steckbriefs mitsenden. */
final class TraceContextTest extends TestCase
{
    use RefreshDatabase;

    private const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

    /** @var list<Request> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.events.source' => 'https://ident.example', 'ident.issuer' => 'https://ident.example',
            'ident.signing_keys' => ['claims' => 'k-claims', 'intent' => 'k-intent', 'events' => 'k-events']]);
        Http::fake(function (Request $request) {
            $this->requests[] = $request;

            return Http::response('', 204);
        });
    }

    public function test_event_from_zitadel_request_carries_incoming_trace(): void
    {
        $this->connectModule('glossary', events: ['ident.user.deleted']);
        Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-51']);
        $json = (string) json_encode(['event_type' => 'user.removed', 'aggregateID' => 'z-51']);
        $this->call('POST', '/api/v1/zitadel/events', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, 'k-events'),
            'HTTP_TRACEPARENT' => '00-'.self::TRACE.'-00f067aa0ba902b7-01'], $json)->assertNoContent();

        $this->assertCount(1, $this->requests);
        $event = json_decode($this->requests[0]->body());
        $this->assertSame([], Schemas::errors('event', $event));
        $this->assertMatchesRegularExpression('/^00-'.self::TRACE.'-[0-9a-f]{16}-01$/', $event->traceparent);
        $this->assertStringNotContainsString('00f067aa0ba902b7', $event->traceparent, 'eigene span_id');
        // dieselbe Trace-ID steht im Laravel-Context und damit in jedem Protokolleintrag der Anfrage
        $this->assertSame(self::TRACE, Context::get('trace_id'));
        $this->assertStringContainsString(self::TRACE, $this->requests[0]->header(TraceContext::HEADER)[0] ?? '');
    }

    public function test_event_without_incoming_trace_starts_one(): void
    {
        $this->connectModule('glossary', events: ['ident.organization.created']);
        app(Outbox::class)->record('ident.organization.created', ['organization_id' => (string) Str::uuid7()]);
        $event = json_decode($this->requests[0]->body());
        $this->assertSame([], Schemas::errors('event', $event));
        $this->assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/', $event->traceparent);
    }

    public function test_manifest_fetch_sends_traceparent(): void
    {
        TraceContext::start('00-'.self::TRACE.'-00f067aa0ba902b7-01');
        try {
            app(ManifestFetcher::class)->fetch('glossary', 'https://glossary.example');
        } catch (ModuleRejected) {
            // Antwort 204 statt 200: hier zählt nur die Anfrage
        }
        $this->assertStringContainsString(self::TRACE, $this->requests[0]->header(TraceContext::HEADER)[0] ?? '');
    }
}
