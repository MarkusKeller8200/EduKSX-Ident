<?php

namespace Tests\Feature;

use App\Accounts\UnlinkedAccounts;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleRole;
use App\Models\Organization;
use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #81 (I13): Konten ohne abgeschlossene Anmeldung werden nach der Frist gelöscht, mit Eintrag im Löschregister. */
final class UnlinkedAccountsTest extends TestCase
{
    use RefreshDatabase;

    private function edulogAccount(string $tech, int $ageDays): Account
    {
        $this->travel(-$ageDays)->days();
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'edulog_tech_id' => $tech,
            'display_name' => 'Lara Lehrer', 'email' => 'l.lehrer@musterhausen.example']);
        $this->travelBack();

        return $account;
    }

    public function test_unlinked_account_is_deleted_after_the_deadline(): void
    {
        $org = Organization::query()->create(['name' => 'Schule A']);
        $old = $this->edulogAccount('tech-old', 31);
        Membership::query()->create(['account_id' => $old->id, 'organization_id' => $org->id, 'status' => 'proposed',
            'org_role' => 'member', 'source' => 'edulog']);
        $young = $this->edulogAccount('tech-young', 29);

        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();

        $this->assertSame([$young->id], Account::query()->pluck('id')->all());
        $this->assertSame(0, Membership::query()->count(), 'Vorschläge gehen mit dem Konto');
        $entries = $this->registerEntries();
        $this->assertCount(1, $entries);
        $this->assertSame(['account', $old->id, 'unlinked_expired'], [$entries[0]['kind'], $entries[0]['id'], $entries[0]['reason']]);
        $register = (string) file_get_contents($this->deletionRegister);
        foreach (['Lara', 'l.lehrer', 'tech-old'] as $value) {
            $this->assertStringNotContainsString($value, $register, 'keine Personendaten im Löschregister');
        }
    }

    public function test_linked_account_stays_untouched(): void
    {
        $this->travel(-400)->days();
        $linked = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-1', 'edulog_tech_id' => 'tech-1']);
        $this->travelBack();

        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();

        $this->assertSame([$linked->id], Account::query()->pluck('id')->all());
        $this->assertSame([], $this->registerEntries());
    }

    public function test_deadline_is_configurable(): void
    {
        config(['ident.accounts.unlinked_days' => 7]);
        $this->edulogAccount('tech-8', 8);

        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();

        $this->assertSame(0, Account::query()->count());
    }

    /** Wurde ein Vorschlag schon bestätigt, erfahren die Module vom Wegfall (membership.removed, role.changed). */
    public function test_confirmed_membership_is_reported_as_removed(): void
    {
        Bus::fake();
        config(['ident.events.source' => 'https://ident.example']);
        $this->connectModule('glossary', events: ['ident.membership.removed', 'ident.role.changed']);
        $org = Organization::query()->create(['name' => 'Schule A']);
        $account = $this->edulogAccount('tech-c', 40);
        $m = Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org->id,
            'status' => 'proposed', 'org_role' => 'member', 'source' => 'edulog']);
        app(Memberships::class)->confirm($m, null, ['glossary' => ['reader']]);
        $this->assertGreaterThan(0, DB::table('data_changes')->count());

        $this->artisan('ident:accounts', ['action' => 'prune-unlinked'])->assertSuccessful();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(0, ModuleRole::query()->count());
        $types = OutboxEvent::query()->pluck('type')->all();
        $this->assertContains('ident.membership.removed', $types);
        $this->assertContains('ident.role.changed', $types);
        $this->assertNotContains('ident.user.deleted', $types, 'ohne subject kennt kein Modul die Person');
    }

    /** Ist das Register nicht beschreibbar, wird nichts gelöscht (B3: keine Löschung ohne Registereintrag). */
    public function test_nothing_is_deleted_without_register(): void
    {
        config(['ident.deletion_register' => '/proc/ident-nicht-beschreibbar/register.jsonl']);
        $this->edulogAccount('tech-r', 40);

        try {
            app(UnlinkedAccounts::class)->prune();
            $this->fail('Ohne Register darf die Löschung nicht gelingen.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Löschregister nicht beschreibbar.', $e->getMessage());
        }

        $this->assertSame(1, Account::query()->count());
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('ident:accounts')->assertSuccessful();
    }
}
