<?php

namespace Tests\Feature;

use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Accounts\AccountStatus;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\ModuleRole;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Bestandsabgleich je Konto ohne Organisation (#169, KONZEPT-BESTANDSABGLEICH BA17). Nur erfundene Daten. */
final class AccountFormTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const ORDER = 'BET-2026-169';

    private string $token;

    private Account $first;

    private Account $second;

    protected function setUp(): void
    {
        $this->rolesSetUp();
        config(['ident.accounts_status.enabled' => true]);
        $this->token = $this->moduleInstance('glossary-a', 'ident:accounts.status', $this->schuleA);
        [$this->first, $this->second] = [$this->person('900'), $this->person('901')];
    }

    private function row(string $name = 'glossary-a'): ModuleInstance
    {
        return ModuleInstance::query()->where('name', $name)->sole();
    }

    /** @param  array<string, mixed>  $options */
    private function form(string $action, Account $by, string $operator, array $options = [], string $name = 'glossary-a'): int
    {
        return $this->withoutMockingConsoleOutput()->artisan('ident:instance', ['action' => $action, 'instance' => $name,
            '--by' => $by->id, '--order' => self::ORDER, '--operator' => $operator, ...$options]);
    }

    private function perAccount(string $name = 'glossary-a'): void
    {
        $this->assertSame(0, $this->form('form', $this->first, 'op-1', ['--form' => 'account'], $name));
        $this->assertSame(0, $this->form('approve-form', $this->second, 'op-2', [], $name));
    }

    /** @param  list<array<string, string>>  $entries */
    private function ask(array $entries): TestResponse
    {
        return $this->postJson('/api/v1/accounts/status', ['issuer' => self::ISSUER, 'accounts' => $entries], ['Authorization' => "Bearer {$this->token}"]);
    }

    /** @return array<string, string> */
    private function statuses(string ...$subjects): array
    {
        $accounts = $this->ask(array_map(fn (string $s): array => ['subject' => $s], array_values($subjects)))->assertOk()->json('accounts');

        return array_column($accounts, 'status', 'subject');
    }

    public function test_the_four_statuses_without_naming_an_organization(): void
    {
        $this->perAccount();
        $this->grant($this->person('s-aktiv', $this->schuleA), 'pedagogy.teacher', $this->person('902', $this->schuleA));
        $this->person('s-ohne', $this->schuleA);
        // Zuweisung nur an einer Schule, die nicht zu dieser Instanz gehört
        $this->grant($this->person('s-fremd', $this->schuleB), 'pedagogy.teacher', $this->person('903', $this->schuleB), null, $this->schuleB);

        $r = $this->ask([['subject' => 's-aktiv'], ['subject' => 's-ohne'], ['subject' => 's-fremd'], ['subject' => 's-niemand']])->assertOk();

        $this->assertSame([['subject' => 's-aktiv', 'status' => 'active'], ['subject' => 's-ohne', 'status' => 'unassigned'],
            ['subject' => 's-fremd', 'status' => 'removed'], ['subject' => 's-niemand', 'status' => 'unknown']], $r->json('accounts'));
        $this->assertStringNotContainsString('organi', (string) $r->getContent());
        $this->assertSame(['issuer', 'state_id', 'generated_at', 'accounts'], array_keys($r->json()));
    }

    public function test_one_assignment_in_any_organization_of_the_instance_is_enough(): void
    {
        $this->artisan('ident:instance', ['action' => 'assign', 'instance' => 'glossary-a', 'organization' => $this->schuleB->id, '--operator' => 'op-1'])->assertSuccessful();
        $this->perAccount();
        $this->grant($this->person('s-beide', $this->schuleA, $this->schuleB), 'pedagogy.teacher', $this->person('904', $this->schuleB), null, $this->schuleB);

        $this->assertSame(['s-beide' => 'active'], $this->statuses('s-beide'));
    }

    public function test_locks_do_not_change_the_status_but_the_end_of_an_assignment_does(): void
    {
        $this->perAccount();
        $by = $this->person('905', $this->schuleA);
        $teacher = $this->person('s-sperre', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by);
        $service = app(RoleAssignments::class);

        $service->suspend($assignment, self::ORDER, 'op-1');
        DB::table('account_locks')->insert(['account_id' => $teacher->id, 'cause' => 'locked', 'created_at' => now()]);
        $this->assertSame(['s-sperre' => 'active'], $this->statuses('s-sperre'), 'Sperren gehen über den Sperrstand (MX13)');

        $service->revoke($assignment->refresh(), self::ORDER, 'op-1');
        $this->assertSame(['s-sperre' => 'unassigned'], $this->statuses('s-sperre'));
    }

    public function test_requested_expired_and_unmapped_assignments_do_not_count(): void
    {
        $this->perAccount();
        $by = $this->person('906', $this->schuleA);
        $this->grant($this->person('s-antrag', $this->schuleA), 'administration.clerk', $by, null, null, new DateTimeImmutable('+30 days'));
        $this->grant($this->person('s-ende', $this->schuleA), 'pedagogy.teacher', $by, null, null, new DateTimeImmutable('+1 day'));
        $this->grant($this->person('s-andere', $this->schuleA), 'administration.hr', $by);
        $this->travel(2)->days();

        $this->assertSame(['s-antrag' => 'unassigned', 's-ende' => 'unassigned', 's-andere' => 'unassigned'], $this->statuses('s-antrag', 's-ende', 's-andere'));
    }

    public function test_a_platform_role_counts_only_without_organization(): void
    {
        $this->hybridManifest();
        $person = $this->person('s-betrieb');
        $service = app(PlatformAssignments::class);
        $request = $service->request($this->glossary, $person, 'platform_admin', new DateTimeImmutable('+60 days'), $this->first, self::ORDER, 'op-1');
        $assignment = $service->approve($request, $this->second, self::ORDER, 'op-2');

        $pair = [['subject' => 's-betrieb', 'organization_id' => $this->schuleA->id]];
        $this->assertSame('removed', $this->ask($pair)->assertOk()->json('accounts.0.status'));
        $this->perAccount();
        $this->assertSame(['s-betrieb' => 'active'], $this->statuses('s-betrieb'));
        $service->suspend($assignment->refresh(), self::ORDER, 'op-1');
        $this->assertSame(['s-betrieb' => 'active'], $this->statuses('s-betrieb'));
        $this->travel(61)->days();
        $this->assertSame(['s-betrieb' => 'removed'], $this->statuses('s-betrieb'));
    }

    public function test_function_roles_count_with_organization_too_and_old_module_roles_no_longer(): void
    {
        $this->grant($this->person('s-neu', $this->schuleA), 'pedagogy.teacher', $this->person('907', $this->schuleA));
        $old = $this->person('s-alt', $this->schuleA);
        ModuleRole::query()->create(['membership_id' => Membership::query()->where('account_id', $old->id)->sole()->id, 'module' => 'glossary', 'role' => 'reader']);

        $r = $this->ask([['subject' => 's-neu', 'organization_id' => $this->schuleA->id], ['subject' => 's-alt', 'organization_id' => $this->schuleA->id]])->assertOk();

        $this->assertSame(['active', 'unassigned'], array_column($r->json('accounts'), 'status'), 'wie im Token des Moduls');
    }

    public function test_the_other_form_and_mixed_requests_are_rejected_without_values(): void
    {
        $log = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$log): void {
            $log[] = [$e->message, $e->context];
        });
        $with = ['subject' => 's-geheim', 'organization_id' => $this->schuleA->id];
        $this->ask([['subject' => 's-geheim']])->assertStatus(422)->assertJsonPath('code', 'account_form_not_allowed');
        $this->ask([$with])->assertOk();
        $this->perAccount();
        $answers = [
            $this->ask([$with])->assertStatus(422)->assertJsonPath('code', 'account_form_not_allowed'),
            $this->ask([['subject' => 's-anders'], $with])->assertStatus(422)->assertJsonPath('code', 'account_form_not_allowed'),
            $this->ask([['subject' => 's-geheim'], $with])->assertStatus(422)->assertJsonPath('code', 'validation_failed'),
            $this->ask([['subject' => 's-geheim'], ['subject' => 's-geheim']])->assertStatus(422)->assertJsonPath('code', 'validation_failed'),
            $this->postJson('/api/v1/accounts/status', ['issuer' => self::ISSUER, 'accounts' => [['subject' => 's-geheim', 'organization_id' => null]]],
                ['Authorization' => "Bearer {$this->token}"])->assertStatus(422)->assertJsonPath('code', 'validation_failed'),
        ];
        foreach ($answers as $answer) {
            $this->assertStringNotContainsString('s-geheim', (string) $answer->getContent());
        }
        $this->statuses('s-geheim', 's-anders');
        $this->assertStringNotContainsString('s-geheim', (string) json_encode($log));
        $line = collect($log)->where(0, 'ident.accounts_status')->last();
        $this->assertSame(['pairs' => 2, 'active' => 0, 'unassigned' => 0, 'removed' => 0, 'unknown' => 2], array_diff_key($line[1], ['instance' => 1]));
    }

    public function test_only_two_persons_change_the_form(): void
    {
        $this->assertSame(1, $this->form('approve-form', $this->second, 'op-2'), 'kein Antrag');
        $this->assertSame(0, $this->form('form', $this->first, 'op-1', ['--form' => 'account']));
        $this->assertSame('organization', $this->row()->account_form);
        $this->assertSame(1, $this->form('form', $this->first, 'op-1', ['--form' => 'account']), 'schon beantragt');
        $this->assertSame(1, $this->form('approve-form', $this->first, 'op-2'), 'gleiches Konto');
        $this->assertSame(1, $this->form('approve-form', $this->second, 'OP-1'), 'gleiches Kürzel');
        DB::table('account_locks')->insert(['account_id' => $this->second->id, 'cause' => 'locked', 'created_at' => now()]);
        $this->assertSame(1, $this->form('approve-form', $this->second, 'op-2'), 'gesperrtes Konto');
        DB::table('account_locks')->delete();
        $this->assertSame(0, $this->form('approve-form', $this->second, 'op-2'));
        $instance = $this->row();
        $this->assertSame(['account', null, null], [$instance->account_form, $instance->form_request, $instance->form_requested_by]);

        $this->assertSame(1, $this->form('form', $this->first, 'op-1', ['--form' => 'organization']), 'Rückweg nur mit Bestätigung');
        $this->assertSame(0, $this->form('form', $this->first, 'op-1', ['--form' => 'organization', '--stores-organization' => true]));
        $this->assertSame(0, $this->form('reject-form', $this->second, 'op-2'));
        $this->assertSame('account', $this->row()->account_form);

        $actions = DB::table('security_events')->where('action', 'like', 'ident.instance.form%')->orderBy('id')->get();
        $this->assertSame(1, $actions->filter(fn ($e) => $e->action === 'ident.instance.form_approved' && ! str_contains((string) $e->details, 'denied'))->count());
        $this->assertStringContainsString(self::ORDER, (string) $actions->last()?->details);
        $this->assertStringContainsString('"stores_organization":true', (string) $actions->last()?->details);

        // Entfernen und neu anlegen führt nicht an der zweiten Person vorbei
        app(ModuleInstances::class)->remove(new OperatorActor('op-1'), $this->row());
        app(ModuleInstances::class)->add(new OperatorActor('op-1'), $this->glossary, 'glossary-neu', ['ident:accounts.status'], [$this->schuleA]);
        $this->assertSame('account', $this->row('glossary-neu')->account_form);
    }

    public function test_old_requests_expire_and_a_deleted_requester_cannot_be_confirmed(): void
    {
        $this->form('form', $this->first, 'op-1', ['--form' => 'account']);
        $this->first->delete();
        $this->assertSame(1, $this->form('approve-form', $this->second, 'op-2'));
        $this->travel(31)->days();
        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('ident:instance', ['action' => 'prune-audit']));
        $this->assertNull($this->row()->form_request);
        $this->assertSame(1, DB::table('security_events')->where('action', 'ident.instance.form_expired')->count());
    }

    public function test_two_instances_of_a_module_never_use_both_forms_for_one_organization(): void
    {
        $this->moduleInstance('glossary-zwei', 'ident:accounts.status', $this->schuleA);
        $this->assertSame(1, $this->form('form', $this->first, 'op-1', ['--form' => 'account']), 'die zweite Instanz fragt mit Organisation');
        $this->withoutMockingConsoleOutput()->artisan('ident:instance', ['action' => 'unassign', 'instance' => 'glossary-zwei', 'organization' => $this->schuleA->id, '--operator' => 'op-1']);
        $this->perAccount();
        $this->assertSame(1, $this->withoutMockingConsoleOutput()->artisan('ident:instance', ['action' => 'assign', 'instance' => 'glossary-zwei', 'organization' => $this->schuleA->id, '--operator' => 'op-1']));

        $this->withoutMockingConsoleOutput()->artisan('ident:instance', ['action' => 'add', 'instance' => 'glossary-drei', '--module' => 'glossary', '--operator' => 'op-1',
            '--scope' => ['ident:accounts.status'], '--organization' => [$this->schuleA->name]]);
        $this->assertSame('account', $this->row('glossary-drei')->account_form, 'neue Instanzen übernehmen die Form');
    }

    public function test_queries_do_not_grow_with_the_number_of_accounts(): void
    {
        $this->perAccount();
        $by = $this->person('908', $this->schuleA);
        $count = function (int $n) use ($by): int {
            $entries = [];
            foreach (range(1, $n) as $i) {
                $this->grant($this->person("q{$n}-{$i}", $this->schuleA), 'pedagogy.teacher', $by);
                $entries[] = ['subject' => "q{$n}-{$i}"];
            }
            $instance = $this->row();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = app(AccountStatus::class)->resolve($instance, self::ISSUER, $entries);
            DB::disableQueryLog();
            $this->assertSame(array_fill(0, $n, 'active'), array_column($result, 'status'));

            return count(DB::getQueryLog());
        };

        $this->assertSame($count(2), $count(15));
    }
}
