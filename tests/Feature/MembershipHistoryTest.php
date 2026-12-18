<?php

namespace Tests\Feature;

use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use EduKSX\Core\Data\DataChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Historie der Zugehörigkeiten (#13): Bestätigen, Ablehnen und Rollenänderungen mit Person und Zeitpunkt. */
final class MembershipHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::query()->create(['name' => 'Schule A']);
        // Rollen nur aus dem Steckbrief angeschlossener Module (#12)
        $this->connectModule('glossary', ['reader', 'editor']);
        $this->connectModule('registry', ['reader']);
    }

    private function account(string $subject, ?string $name = null): Account
    {
        return Account::query()->create(['issuer' => 'https://ident.example', 'subject' => $subject, 'display_name' => $name]);
    }

    private function membership(Account $account, string $status = 'proposed', string $role = 'member'): Membership
    {
        return Membership::query()->create(['account_id' => $account->id, 'organization_id' => $this->org->id,
            'status' => $status, 'org_role' => $role, 'source' => 'edulog']);
    }

    /** @return list<object> */
    private function history(Membership $m): array
    {
        return DB::table('data_changes')->where('subject_type', 'memberships')->where('subject_id', $m->id)
            ->orderBy('id')->get()->all();
    }

    public function test_confirmation_by_admin_records_person_time_and_roles(): void
    {
        $admin = $this->account('a', 'Ada Admin');
        $this->membership($admin, 'confirmed', 'admin');
        $m = $this->membership($this->account('p'));

        $this->travelTo('2026-12-18 08:00:00');
        app(Memberships::class)->confirm($m, $admin, ['glossary' => ['reader', 'editor', 'reader']]);

        $rows = $this->history($m);
        $this->assertSame(['created', 'updated', 'updated'], array_column($rows, 'action'));
        [, $status, $roles] = $rows;

        $this->assertSame('admin', $status->actor_type);
        $this->assertSame($admin->id, $status->actor_id);
        $this->assertSame('2026-12-18 08:00:00', $status->occurred_at);
        $this->assertSame($this->org->id, $status->organization_id);
        $changes = json_decode($status->changes, true);
        $this->assertSame(['old' => 'proposed', 'new' => 'confirmed'], $changes['status']);
        $this->assertSame($admin->id, $changes['decided_by']['new']);

        $this->assertSame('admin', $roles->actor_type);
        $this->assertSame($status->transaction_id, $roles->transaction_id, 'gleiche Transaktion wie der Entscheid');
        $this->assertSame(['module_roles' => ['old' => [], 'new' => ['glossary' => ['editor', 'reader']]]],
            json_decode($roles->changes, true));
    }

    public function test_role_change_records_before_and_after_and_unchanged_roles_add_nothing(): void
    {
        $m = $this->membership($this->account('p'));
        $service = app(Memberships::class);
        $service->confirm($m, null, ['glossary' => ['reader']]);
        $count = count($this->history($m));

        $this->travel(1)->minutes();
        $service->confirm($m, null, ['glossary' => ['reader']]);
        $this->assertCount($count + 1, $this->history($m), 'nur decided_at ändert sich, keine Rollenzeile');

        $service->confirm($m, null, ['glossary' => ['editor'], 'registry' => ['reader']]);
        $last = $this->history($m)[array_key_last($this->history($m))];
        $this->assertSame('platform', $last->actor_type);
        $this->assertNull($last->actor_id);
        $this->assertSame(['old' => ['glossary' => ['reader']], 'new' => ['glossary' => ['editor'], 'registry' => ['reader']]],
            json_decode($last->changes, true)['module_roles']);
    }

    public function test_rejection_removes_roles_in_history(): void
    {
        $m = $this->membership($this->account('p'));
        $service = app(Memberships::class);
        $service->confirm($m, null, ['glossary' => ['reader']]);
        $service->reject($m->refresh(), null);

        $rows = $this->history($m);
        $status = json_decode($rows[count($rows) - 2]->changes, true);
        $this->assertSame(['old' => 'confirmed', 'new' => 'rejected'], $status['status']);
        $this->assertSame(['old' => ['glossary' => ['reader']], 'new' => []],
            json_decode($rows[count($rows) - 1]->changes, true)['module_roles']);
        $this->assertSame(0, $m->moduleRoles()->count());
    }

    public function test_history_command_lists_entries(): void
    {
        $admin = $this->account('a', 'Ada Admin');
        $this->membership($admin, 'confirmed', 'admin');
        $m = $this->membership($this->account('p'));
        app(Memberships::class)->confirm($m, $admin, ['glossary' => ['reader']]);

        $this->artisan('ident:history', ['membership' => $m->id])
            ->expectsOutputToContain('Ada Admin (admin '.$admin->id.')')
            ->expectsOutputToContain('status: proposed → confirmed')
            ->expectsOutputToContain('module_roles: – → glossary:reader')
            ->assertSuccessful();

        $this->artisan('ident:history', ['membership' => '01900000-0000-7000-8000-000000000000'])->assertFailed();
    }

    public function test_actor_is_reset_after_decision(): void
    {
        $m = $this->membership($this->account('p'));
        app(Memberships::class)->confirm($m, null);

        $this->assertSame('system', DataChanges::actor()->type);
    }

    public function test_deleted_account_is_no_longer_named_as_actor(): void
    {
        $admin = $this->account('z-admin', 'Ada Admin');
        $this->membership($admin, 'confirmed', 'admin');
        $m = $this->membership($this->account('p'));
        app(Memberships::class)->confirm($m, $admin, ['glossary' => ['reader']]);

        DataChanges::forget($admin->id);   // wie EventsController bei user.removed

        $this->assertSame(0, DB::table('data_changes')->where('actor_id', $admin->id)->count());
        $this->artisan('ident:history', ['membership' => $m->id])
            ->expectsOutputToContain(DataChanges::DELETED_LABEL)
            ->assertSuccessful();
    }
}
