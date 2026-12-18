<?php

namespace Tests\Feature;

use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Outbox\IdentEvents;
use App\Zitadel\SignatureVerifier;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Ereignisse auslösen (#10): Arten nach Plattform S4, nur IDs, alle gegen event.schema.json. */
final class IdentEventsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{host: string, event: object}> */
    private array $sent = [];

    private int $sequence = 0;

    private const ALL = ['ident.user.updated', 'ident.user.disabled', 'ident.user.deleted', 'ident.organization.created',
        'ident.organization.updated', 'ident.organization.deleted', 'ident.membership.added', 'ident.membership.removed',
        'ident.role.changed'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ident.events.source' => 'https://ident.example', 'ident.issuer' => 'https://ident.example',
            'ident.signing_keys' => ['claims' => 'k-claims', 'intent' => 'k-intent', 'events' => 'k-events']]);
        Http::fake(function (Request $request) {
            $event = json_decode($request->body());
            $this->assertSame([], Schemas::errors('event', $event), 'Ereignis entspricht nicht event.schema.json');
            $this->sent[] = ['host' => (string) parse_url($request->url(), PHP_URL_HOST), 'event' => $event];

            return Http::response('', 204);
        });
        $this->connectModule('glossary', ['reader', 'editor'], self::ALL);
        $this->connectModule('codex', ['reader'], self::ALL);
    }

    /** @return list<string> «host type» der gesendeten Ereignisse */
    private function sent(): array
    {
        $out = array_map(fn (array $s) => $s['host'].' '.$s['event']->type, $this->sent);
        $this->sent = [];

        return $out;
    }

    private function zitadel(string $type, string $user): void
    {
        $json = (string) json_encode(['event_type' => $type, 'aggregateID' => $user]);
        $this->call('POST', '/api/v1/zitadel/events', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_ZITADEL_SIGNATURE' => SignatureVerifier::sign($json, 'k-events', time() - (++$this->sequence))], $json)->assertNoContent();
    }

    private function membership(string $subject = 'z-1'): Membership
    {
        $org = Organization::query()->firstOrCreate(['name' => 'Schule Ereignis']);
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => $subject]);

        return Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'manual']);
    }

    public function test_confirm_emits_membership_added_and_role_changed_for_affected_module_only(): void
    {
        $m = $this->membership();
        $this->artisan('ident:confirm', ['membership' => $m->id, '--role' => ['glossary:reader']])->assertSuccessful();

        $this->assertSame(['codex.example ident.membership.added', 'glossary.example ident.membership.added',
            'glossary.example ident.role.changed'], $this->sent());
    }

    public function test_role_changes_and_reject_after_confirm(): void
    {
        $m = $this->membership();
        $memberships = app(Memberships::class);
        $memberships->confirm($m, null, ['glossary' => ['reader']]);
        $this->sent = [];

        // nur Codex neu, Glossary unverändert
        $memberships->confirm($m->refresh(), null, ['glossary' => ['reader'], 'codex' => ['reader']]);
        $this->assertSame(['codex.example ident.role.changed'], $this->sent());

        $memberships->reject($m->refresh(), null);
        $events = $this->sent;
        $this->assertSame(['codex.example ident.membership.removed', 'glossary.example ident.membership.removed',
            'codex.example ident.role.changed', 'glossary.example ident.role.changed'], $this->sent());
        $this->assertSame([], $events[3]['event']->data->roles);
        $this->assertSame($m->account_id, $events[3]['event']->data->user_id);
        $this->assertObjectNotHasProperty('email', $events[0]['event']->data);
        // #87: Module ordnen den Entzug über Aussteller und Subjekt ihrem Konto zu
        $this->assertSame(['organization_id' => $m->organization_id, 'user_id' => $m->account_id, 'subject' => 'z-1',
            'role' => 'member'], (array) $events[0]['event']->data);
        $this->assertSame('z-1', $events[3]['event']->data->subject);
    }

    public function test_membership_and_role_events_carry_subject(): void
    {
        $m = $this->membership('z-87');
        app(Memberships::class)->confirm($m, null, ['glossary' => ['reader']]);

        $data = array_map(fn (array $s) => (array) $s['event']->data, $this->sent);
        $this->assertCount(3, $data);   // added an beide Module, role.changed nur an Glossary
        foreach ($data as $d) {
            $this->assertSame('z-87', $d['subject']);
            $this->assertSame($m->account_id, $d['user_id']);
        }
    }

    public function test_membership_events_of_account_without_subject_omit_subject(): void
    {
        $org = Organization::query()->firstOrCreate(['name' => 'Schule Ereignis']);
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'edulog_tech_id' => 'tech-87']);
        $m = Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'manual']);
        app(Memberships::class)->confirm($m, null, ['glossary' => ['reader']]);

        $this->assertCount(3, $this->sent);
        foreach ($this->sent as $s) {
            $this->assertObjectNotHasProperty('subject', $s['event']->data);
            $this->assertSame($account->id, $s['event']->data->user_id);
        }
    }

    public function test_zitadel_user_events(): void
    {
        $m = $this->membership('z-77');
        $this->zitadel('user.human.profile.changed', 'z-77');
        $this->zitadel('user.locked', 'z-77');
        $this->zitadel('user.unbekannt', 'z-77');
        $this->zitadel('user.removed', 'z-unbekannt');
        $this->assertSame(['codex.example ident.user.updated', 'glossary.example ident.user.updated',
            'codex.example ident.user.disabled', 'glossary.example ident.user.disabled'], $this->sent());

        $this->zitadel('user.removed', 'z-77');
        $events = $this->sent;
        $this->assertSame(['codex.example ident.user.deleted', 'glossary.example ident.user.deleted'], $this->sent());
        $this->assertSame(['user_id' => $m->account_id, 'subject' => 'z-77'], (array) $events[0]['event']->data);
        $this->assertSame(0, Account::query()->count());
    }

    public function test_account_without_subject_emits_no_user_event(): void
    {
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'edulog_tech_id' => 'tech-1']);
        app(IdentEvents::class)->user('updated', $account);
        $this->assertSame([], $this->sent());
    }

    public function test_organization_events(): void
    {
        $this->artisan('ident:organization', ['name' => 'Schule Neu', '--alias' => ['SN']])->assertSuccessful();
        $this->artisan('ident:organization', ['name' => 'Schule Neu', '--alias' => ['SN']])->assertSuccessful();   // nichts neu
        $this->artisan('ident:organization', ['name' => 'Schule Neu', '--canton' => 'ZH'])->assertSuccessful();
        $this->artisan('ident:organization', ['name' => 'Schule Neu', '--alias' => ['NEU']])->assertSuccessful();
        $this->artisan('ident:organization', ['name' => 'Schule Neu', '--delete' => true])
            ->expectsConfirmation('Organisation «Schule Neu» mit allen Zugehörigkeiten löschen?', 'no')->assertFailed();
        $this->artisan('ident:organization', ['name' => 'Schule Neu', '--delete' => true])
            ->expectsConfirmation('Organisation «Schule Neu» mit allen Zugehörigkeiten löschen?', 'yes')->assertSuccessful();
        $this->artisan('ident:organization', ['name' => 'Gibt es nicht', '--delete' => true])->assertFailed();

        $types = array_values(array_filter($this->sent(), fn (string $s) => str_starts_with($s, 'glossary')));
        $this->assertSame(['glossary.example ident.organization.created', 'glossary.example ident.organization.updated',
            'glossary.example ident.organization.updated', 'glossary.example ident.organization.deleted'], $types);
        $this->assertSame(0, Organization::query()->count());
    }
}
