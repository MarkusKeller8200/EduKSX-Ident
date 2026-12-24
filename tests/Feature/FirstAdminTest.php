<?php

namespace Tests\Feature;

use App\Access\AccountAccess;
use App\Access\FirstAdmin;
use App\Models\Account;
use App\Models\FirstAdminRequest;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Erster Organisations-Admin mit Bestätigung der Schule (#36 T8; E25, E48, E54). Nur erfundene Daten. */
final class FirstAdminTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    private const FUNCTION = 'Präsidium der Schulpflege';

    /** @return array{request: FirstAdminRequest, token: string} */
    private function requested(Account $account): array
    {
        return app(FirstAdmin::class)->create($this->schuleA, $account, self::FUNCTION, GuestAccess::LETTER, 'SCH-2026-17', 'op-1');
    }

    private function redeem(string $token, string $code): TestResponse
    {
        return $this->post('/bestaetigung', ['key' => $token, 'code' => $code]);
    }

    private function ticket(TestResponse $response): string
    {
        $this->assertSame(1, preg_match('/name="ticket" value="([^"]+)"/', (string) $response->getContent(), $m));

        return html_entity_decode($m[1] ?? '');
    }

    /** @param  callable(): mixed  $step */
    private function refused(callable $step, string $contains): void
    {
        try {
            $step();
        } catch (ProblemException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail("Hätte scheitern müssen: {$contains}");
    }

    public function test_school_confirms_with_link_and_code(): void
    {
        $account = $this->person('800', $this->schuleA);
        ['request' => $request, 'token' => $token] = $this->requested($account);
        $this->assertDatabaseCount('role_assignments', 0);
        $first = app(FirstAdmin::class);
        $this->refused(fn () => $first->code($request, GuestAccess::LETTER, 'op-1'), 'verschiedene Kanäle');
        $code = $first->code($request, GuestAccess::PHONE, 'op-1');

        $page = $this->get('/bestaetigung')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertSame([], $page->headers->getCookies());
        $this->redeem($token, 'FALSCH00')->assertStatus(422)->assertSee('stimmt nicht')->assertDontSee('Schule Rollen A')->assertDontSee('Erika Muster');
        $details = $this->redeem($token, strtolower($code))->assertOk()->assertSee('Schule Rollen A')->assertSee('Erika Muster')->assertSee('SCH-2026-17')->assertSee(self::FUNCTION);
        $ticket = $this->ticket($details);
        $this->redeem($token, $code)->assertStatus(422);   // einmal verwendbar

        $this->post('/bestaetigung/entscheid', ['ticket' => $ticket, 'decision' => 'confirm'])->assertStatus(422)->assertSee('nicht selbst');
        $this->assertDatabaseCount('role_assignments', 0);
        $this->post('/bestaetigung/entscheid', ['ticket' => $ticket, 'decision' => 'confirm', 'independent' => '1'])->assertOk()->assertSee('jetzt Organisations-Admin');
        $assignment = RoleAssignment::query()->sole();
        $this->assertSame(['org_admin', RoleAssignment::ACTIVE, $account->id], [$assignment->function_role, $assignment->state, $assignment->account_id]);
        $this->assertSame(FirstAdminRequest::CONFIRMED, $request->refresh()->state);
        $this->post('/bestaetigung/entscheid', ['ticket' => $ticket, 'decision' => 'reject'])->assertStatus(422);
        $this->assertDatabaseHas('security_events', ['action' => 'ident.first_admin.confirmed', 'actor_type' => 'guest']);
        $this->assertDatabaseMissing('guest_accesses', ['token_hash' => $token]);

        $this->refused(fn () => $this->requested($this->person('801', $this->schuleA)), 'wirksamen Organisations-Admin');
    }

    public function test_rejection_expiry_and_withdrawal_give_nothing(): void
    {
        $account = $this->person('810', $this->schuleA);
        $first = app(FirstAdmin::class);
        $this->refused(fn () => $first->create($this->schuleB, $account, self::FUNCTION, GuestAccess::LETTER, 'SCH-1', 'op-1'), 'Zugehörigkeit');
        $this->refused(fn () => $first->create($this->schuleA, $account, 'a@b.example', GuestAccess::LETTER, 'SCH-1', 'op-1'), 'Funktion');

        ['request' => $request, 'token' => $token] = $this->requested($account);
        $this->refused(fn () => $this->requested($account), 'schon ein Antrag offen');
        $ticket = $this->ticket($this->redeem($token, $first->code($request, GuestAccess::PHONE, 'op-1'))->assertOk());
        $this->post('/bestaetigung/entscheid', ['ticket' => $ticket, 'decision' => 'reject'])->assertOk()->assertSee('abgelehnt');
        $this->assertSame(FirstAdminRequest::REJECTED, $request->refresh()->state);

        ['request' => $second, 'token' => $token] = $this->requested($account);
        $first->withdraw($second, 'op-1');
        $this->refused(fn () => $first->code($second->refresh(), GuestAccess::PHONE, 'op-1'), 'Kein Code');

        ['request' => $third, 'token' => $token] = $this->requested($account);
        $this->travel(15)->days();
        $this->refused(fn () => $first->code($third, GuestAccess::PHONE, 'op-1'), 'Kein Code');
        $this->assertSame(1, $first->maintain('planer')['expired']);
        $this->assertSame(FirstAdminRequest::EXPIRED, $third->refresh()->state);
        $this->assertDatabaseCount('role_assignments', 0);
        $this->post('/bestaetigung/entscheid', ['ticket' => 'gefaelscht', 'decision' => 'confirm'])->assertStatus(422);
    }

    public function test_changed_situation_blocks_the_confirmation(): void
    {
        $account = $this->person('820', $this->schuleA);
        ['request' => $request, 'token' => $token] = $this->requested($account);
        $ticket = $this->ticket($this->redeem($token, app(FirstAdmin::class)->code($request, GuestAccess::PHONE, 'op-1'))->assertOk());
        app(AccountAccess::class)->lock($account, 'deactivated');
        $this->post('/bestaetigung/entscheid', ['ticket' => $ticket, 'decision' => 'confirm', 'independent' => '1'])->assertStatus(409)->assertSee('nicht mehr möglich');
        $this->assertDatabaseCount('role_assignments', 0);
        $this->assertSame(FirstAdminRequest::OPEN, $request->refresh()->state);
    }

    public function test_command_shows_link_and_code_once(): void
    {
        $account = $this->person('830', $this->schuleA);
        $this->artisan('ident:first-admin', ['action' => 'create', '--org' => $this->schuleA->id, '--account' => $account->id, '--function' => self::FUNCTION,
            '--channel' => 'letter', '--order' => 'SCH-2026-18', '--operator' => 'op-1'])->expectsOutputToContain('/bestaetigung#eduksx_ga_')->assertSuccessful();
        $id = FirstAdminRequest::query()->sole()->id;
        $this->artisan('ident:first-admin', ['action' => 'code', 'request' => $id, '--channel' => 'phone', '--operator' => 'op-1'])->expectsOutputToContain('Einmalcode')->assertSuccessful();
        $this->artisan('ident:first-admin', ['action' => 'list', '--operator' => 'op-1'])->expectsOutputToContain($id)->assertSuccessful();
        $this->artisan('ident:first-admin', ['action' => 'withdraw', 'request' => $id, '--operator' => 'op-1'])->assertSuccessful();
        $this->artisan('ident:first-admin', ['action' => 'maintain', '--operator' => 'planer'])->assertSuccessful();
        $log = (string) json_encode(DB::table('security_events')->get());
        $this->assertStringNotContainsString('eduksx_ga_', $log);
    }
}
