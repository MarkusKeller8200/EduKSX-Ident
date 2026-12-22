<?php

namespace Tests\Feature;

use App\Accounts\AccountErasure;
use App\Accounts\DeletionRegister;
use App\Accounts\RegisterGuard;
use App\Models\Account;
use App\Models\EventDelivery;
use App\Models\Membership;
use App\Models\ModuleRole;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Outbox\Deliverer;
use App\Outbox\Outbox;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * #84 (DB-Standard B3 Nr. 3 und 4): Das Löschregister ist verschlüsselt, erkennt eine zurückgespielte Datenbank, hält
 * Ident bis zum Anwenden an und löscht beim Anwenden die wiederbelebten Konten erneut, mit Löschereignissen an die
 * Module.
 */
final class DeletionRegisterRestoreTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->org = Organization::query()->create(['name' => 'Schule A']);
        $this->connectModule('glossary', events: ['ident.user.deleted', 'ident.membership.removed', 'ident.role.changed']);
    }

    private function account(?string $subject, string $tech): Account
    {
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => $subject,
            'edulog_tech_id' => $tech]);
        $membership = Membership::query()->create(['account_id' => $account->id, 'organization_id' => $this->org->id,
            'status' => Membership::CONFIRMED, 'org_role' => 'member', 'source' => 'edulog']);
        ModuleRole::query()->create(['membership_id' => $membership->id, 'module' => 'glossary', 'role' => 'reader']);

        return $account;
    }

    /** @return array<string, list<array<string, mixed>>> Stand der Tabellen wie in einer Sicherung */
    private function backup(): array
    {
        $tables = [];
        foreach (['accounts', 'memberships', 'module_roles', RegisterGuard::TABLE] as $table) {
            $tables[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $tables;
    }

    /** @param  array<string, list<array<string, mixed>>>  $backup */
    private function restore(array $backup): void
    {
        foreach (['module_roles', 'memberships', 'accounts', RegisterGuard::TABLE] as $table) {
            DB::table($table)->delete();
        }
        foreach (['accounts', 'memberships', 'module_roles', RegisterGuard::TABLE] as $table) {
            DB::table($table)->insert($backup[$table]);
        }
        OutboxEvent::query()->delete();
    }

    private function erase(Account $account, string $reason): void
    {
        DB::transaction(fn () => app(AccountErasure::class)->erase($account, $reason));
    }

    private function guard(): RegisterGuard
    {
        return app(RegisterGuard::class);
    }

    public function test_restored_database_is_detected_blocked_and_applied(): void
    {
        $linked = $this->account('z-linked', 'tech-a');
        $unlinked = $this->account(null, 'tech-b');
        $kept = $this->account('z-kept', 'tech-c');
        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertSuccessful();
        $backup = $this->backup();
        $stateBefore = RegisterGuard::stateId();

        $this->erase($linked, DeletionRegister::REASON_ZITADEL_REMOVED);
        $this->erase($unlinked, DeletionRegister::REASON_UNLINKED);
        $this->assertSame(RegisterGuard::OK, $this->guard()->status());

        $this->restore($backup);   // ältere Sicherung zurückgespielt: beide Konten leben wieder
        $this->assertSame(3, Account::query()->count());
        $this->assertSame(RegisterGuard::PENDING, $this->guard()->status());
        $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.deletion_register.status', 'fail');
        $this->getJson('/api/v1/me/modules')->assertStatus(503)->assertHeader('Retry-After', '60');

        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertSuccessful();

        $this->assertSame([$kept->id], Account::query()->pluck('id')->all());
        $this->assertSame(1, Membership::query()->count());
        $this->assertSame(RegisterGuard::OK, $this->guard()->status());
        $this->assertNotSame($stateBefore, RegisterGuard::stateId(), 'neue state_id nach dem Anwenden (BA15)');
        $this->assertCount(2, $this->registerEntries(), 'Anwenden schreibt keine neuen Einträge');
        $this->getJson('/health')->assertOk()->assertJsonPath('checks.deletion_register.status', 'ok');

        $types = OutboxEvent::query()->orderBy('type')->get()->map(fn (OutboxEvent $e) => [$e->type, $e->subject])->all();
        $this->assertSame([
            ['ident.membership.removed', $unlinked->id],
            ['ident.role.changed', $unlinked->id],
            ['ident.user.deleted', $linked->id],
        ], $types, 'Löschereignisse erneut an die Module (M2)');
    }

    public function test_linked_account_with_unlinked_entry_is_kept(): void
    {
        // Commit nach dem Registereintrag gescheitert, Konto inzwischen angemeldet: nicht löschen
        $account = $this->account(null, 'tech-a');
        app(DeletionRegister::class)->account((string) $account->id, DeletionRegister::REASON_UNLINKED);
        $account->update(['subject' => 'z-spaeter']);
        DB::table(RegisterGuard::TABLE)->update(['register_bytes' => 0, 'register_entries' => 0]);
        $this->assertSame(RegisterGuard::PENDING, $this->guard()->status());

        $this->artisan('ident:deletion-register', ['action' => 'apply'])
            ->expectsOutputToContain('0 Konten gelöscht, 1 übersprungen')->assertSuccessful();

        $this->assertSame([$account->id], Account::query()->pluck('id')->all());
        $this->assertSame(RegisterGuard::OK, $this->guard()->status());
    }

    public function test_restore_without_new_deletion_is_detected_by_the_guard_nonce(): void
    {
        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertSuccessful();
        $backup = $this->backup();

        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertSuccessful();
        $this->restore($backup);
        $this->assertSame(RegisterGuard::OK, $this->guard()->status(), 'vorherige Kennung gilt noch (Wechsel während einer Prüfung)');

        $restored = $this->backup();
        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertSuccessful();
        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertSuccessful();
        $this->restore($restored);
        $this->assertSame(RegisterGuard::PENDING, $this->guard()->status());
    }

    public function test_shortened_register_is_broken_and_not_applied(): void
    {
        $this->erase($this->account('z-1', 'tech-1'), DeletionRegister::REASON_ZITADEL_REMOVED);
        file_put_contents($this->deletionRegister, '');

        $this->assertSame(RegisterGuard::BROKEN, $this->guard()->status());
        $this->artisan('ident:deletion-register', ['action' => 'tick'])->assertFailed();
        $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.deletion_register.status', 'fail');
    }

    public function test_entries_are_encrypted_and_wrong_key_breaks_the_register(): void
    {
        $legacy = $this->account('z-legacy', 'tech-l');
        $this->erase($legacy, DeletionRegister::REASON_ZITADEL_REMOVED);   // Klartextzeile wie vor #84
        config(['ident.deletion_register_key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $account = $this->account('z-enc', 'tech-e');
        $this->erase($account, DeletionRegister::REASON_ZITADEL_REMOVED);

        $lines = file($this->deletionRegister, FILE_IGNORE_NEW_LINES);
        $this->assertStringStartsWith('{', $lines[0]);
        $this->assertStringStartsWith('enc1:', $lines[1]);
        $this->assertStringNotContainsString((string) $account->id, $lines[1]);
        $this->assertSame([$legacy->id, $account->id], array_column($this->registerEntries(), 'id'));
        $this->assertSame(RegisterGuard::OK, $this->guard()->status());

        $this->artisan('ident:deletion-register', ['action' => 'encrypt-legacy'])
            ->expectsOutputToContain('Nur im Wartungsmodus')->assertFailed();
        $this->app->maintenanceMode()->activate([]);
        try {
            $this->artisan('ident:deletion-register', ['action' => 'encrypt-legacy'])
                ->expectsOutputToContain('1 Zeilen verschlüsselt')->assertSuccessful();
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }
        foreach (file($this->deletionRegister, FILE_IGNORE_NEW_LINES) as $line) {
            $this->assertStringStartsWith('enc1:', $line);
        }
        $this->assertSame([$legacy->id, $account->id], array_column($this->registerEntries(), 'id'));
        $this->assertSame(RegisterGuard::OK, $this->guard()->status(), 'Zähler folgt der neuen Dateigrösse');

        config(['ident.deletion_register_key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $this->assertSame(RegisterGuard::BROKEN, $this->guard()->status());
    }

    public function test_production_requires_a_key(): void
    {
        $account = $this->account('z-prod', 'tech-p');
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->erase($account, DeletionRegister::REASON_ZITADEL_REMOVED);
            $this->fail('Ohne Schlüssel darf in Produktion nichts gelöscht werden.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('IDENT_DELETION_REGISTER_KEY', $e->getMessage());
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $this->assertTrue(Account::query()->whereKey($account->id)->exists());
    }

    public function test_deliveries_wait_while_the_register_is_not_applied(): void
    {
        Http::fake();
        app(Outbox::class)->record('ident.user.deleted', ['user_id' => (string) str()->uuid(), 'subject' => 'z-x']);
        $delivery = EventDelivery::query()->firstOrFail();
        file_put_contents($this->deletionRegister, "{\"kind\":\"account\",\"id\":\"x\",\"at\":\"x\",\"reason\":\"x\"}\n", FILE_APPEND);

        app(Deliverer::class)->deliver($delivery, 0);

        Http::assertNothingSent();
        $this->assertSame(0, $delivery->refresh()->attempts);
    }

    public function test_other_scheduled_tasks_wait_while_the_register_is_not_applied(): void
    {
        file_put_contents($this->deletionRegister, "{\"kind\":\"account\",\"id\":\"x\",\"at\":\"x\",\"reason\":\"x\"}\n", FILE_APPEND);
        $this->assertFalse($this->guard()->applied());

        $events = collect(app(Schedule::class)->events());
        // nur die Aufgaben von Ident; die Aufgaben von eduksx/core (Ablauf Debug/Notfall, Prüfpunkt) tragen keine
        // Personendaten aus Ident und laufen weiter
        $events = $events->filter(fn ($e) => str_starts_with((string) $e->description, 'ident-'));
        $gated = $events->reject(fn ($e) => str_contains((string) $e->command, 'deletion-register'));
        $this->assertNotEmpty($gated);
        foreach ($gated as $event) {
            $this->assertFalse($event->filtersPass($this->app), (string) $event->command);
        }
        $tick = $events->first(fn ($e) => str_contains((string) $e->command, 'deletion-register'));
        $this->assertTrue($tick->filtersPass($this->app));
    }

    /** Meldungen geplanter Befehle dürfen nicht nach /dev/null gehen (#144); im Image zeigt die Einstellung auf stderr. */
    public function test_scheduled_commands_write_to_the_configured_log(): void
    {
        $this->assertStringContainsString('IDENT_SCHEDULE_OUTPUT=/dev/stderr', (string) file_get_contents(base_path('Dockerfile')));
        config(['ident.schedule_output' => '/dev/stderr']);
        $this->app->forgetInstance(Schedule::class);
        Facade::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_starts_with((string) $e->description, 'ident-'));
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $this->assertSame(['/dev/stderr', true], [$event->output, $event->shouldAppendOutput], (string) $event->command);
        }
    }

    public function test_operator_commands_wait_while_the_register_is_not_applied(): void
    {
        file_put_contents($this->deletionRegister, "{\"kind\":\"account\",\"id\":\"x\",\"at\":\"x\",\"reason\":\"x\"}\n", FILE_APPEND);

        $this->artisan('ident:organization', ['name' => 'Schule B'])
            ->expectsOutputToContain('Löschregister nicht angewendet')->assertFailed();
        $this->artisan('ident:history', ['membership' => (string) str()->uuid()])
            ->expectsOutputToContain('Löschregister nicht angewendet')->assertFailed();
        $this->assertSame(1, Organization::query()->count());
    }
}
