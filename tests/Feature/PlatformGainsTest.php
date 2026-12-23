<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Access\PlatformAssignments;
use App\Models\Account;
use App\Models\ModuleAccessManifest;
use App\Models\PlatformAssignment;
use EduKSX\Core\Access\AccessManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Neue Rechte einer Plattformrolle brauchen eine zweite Person (#173, KONZEPT-ROLLEN §8k FS9). Nur erfundene Daten. */
final class PlatformGainsTest extends TestCase
{
    use RefreshDatabase, RoleFixtures {
        RoleFixtures::setUp as private rolesSetUp;
    }

    private const ORDER = 'BET-2026-173';

    private Account $first;

    private Account $second;

    private Account $holder;

    protected function setUp(): void
    {
        $this->rolesSetUp();
        [$this->first, $this->second, $this->holder] = [$this->person('970'), $this->person('971'), $this->person('972')];
        $this->approveAccess($this->manifest());
        $service = app(PlatformAssignments::class);
        $service->approve($service->request($this->glossary, $this->holder, 'support', now()->addMonths(6)->toDateTimeImmutable(), $this->first, self::ORDER, 'op-1'), $this->second, self::ORDER, 'op-2');
    }

    /**
     * @param  list<string>  $support
     * @param  array<string, mixed>  $write
     * @return array<string, mixed>
     */
    private function manifest(array $support = ['tickets.read'], array $write = []): array
    {
        $platform = ['context' => 'platform', 'protection' => 'privileged', 'step_up' => true, 'scope_types' => []];
        $access = self::access();
        $access['mode'] = 'hybrid';
        $access['abilities'] = array_map(fn (array $a): array => [...$a, 'context' => 'organization'], $access['abilities']);
        $access['abilities'] += [
            'tickets.read' => self::ability([...$platform, 'label' => 'Meldungen lesen']),
            'tickets.write' => self::ability([...$platform, 'label' => 'Meldungen bearbeiten', ...$write]),
            'rights.manage' => self::ability([...$platform, 'category' => 'access', 'label' => 'Rechte verwalten']),
        ];
        $access['roles'] += ['support' => $support, 'platform_admin' => ['rights.manage']];

        return $access;
    }

    /** @param  array<string, mixed>  $access */
    private function record(array $access): string
    {
        $this->travel(2)->seconds();   // zuletzt freigegeben gilt, auf die Sekunde genau
        $this->glossary->forceFill(['manifest' => [...$this->glossary->manifest, 'access' => $access]])->save();
        $this->assertSame([], app(AccessRegister::class)->record($this->glossary));

        return AccessManifest::fingerprint($access);
    }

    private function step(string $action, string $fingerprint, ?Account $by, string $operator): int
    {
        return $this->artisan('ident:module', ['action' => $action, 'module' => 'glossary', '--fingerprint' => $fingerprint, '--operator' => $operator,
            ...($by === null ? [] : ['--by' => $by->id, '--order' => self::ORDER])])->run();
    }

    private function approveBoth(string $fingerprint): void
    {
        $this->assertSame(0, $this->step('approve-access', $fingerprint, $this->first, 'op-1'));
        $this->assertSame(0, $this->step('confirm-access', $fingerprint, $this->second, 'op-2'));
    }

    private function current(): ?string
    {
        return app(AccessRegister::class)->current($this->glossary)?->fingerprint;
    }

    public function test_a_protected_gain_waits_for_an_independent_second_person(): void
    {
        $before = $this->current();
        $new = $this->record($this->manifest(['tickets.read', 'tickets.write']));

        $this->assertSame(1, $this->step('approve-access', $new, null, 'op-1'), 'ohne Konto und Auftrag');
        $this->assertSame(1, $this->step('confirm-access', $new, $this->second, 'op-2'), 'kein Antrag');
        $this->assertSame(0, $this->step('approve-access', $new, $this->first, 'op-1'));
        $this->assertSame($before, $this->current(), 'der Antrag gibt nichts frei');
        $this->assertSame(1, $this->step('confirm-access', $new, $this->first, 'op-2'), 'gleiches Konto');
        $this->assertSame(1, $this->step('confirm-access', $new, $this->second, 'OP-1'), 'gleiches Kürzel');
        $this->assertSame(1, $this->step('confirm-access', $new, $this->holder, 'op-3'), 'gewinnt selbst Rechte');
        $this->assertSame($before, $this->current());

        $this->assertSame(0, $this->step('confirm-access', $new, $this->second, 'op-2'));
        $this->assertSame($new, $this->current());
        $release = ModuleAccessManifest::query()->where('fingerprint', $new)->sole();
        $this->assertSame([null, null, null], [$release->requested_by, $release->requested_operator, $release->requested_at]);
        $details = (string) DB::table('security_events')->where('action', 'ident.module.access_approved')->orderByDesc('id')->value('details');
        $this->assertStringContainsString($this->second->id, $details);
        $this->assertStringContainsString(self::ORDER, $details);
    }

    public function test_a_changed_right_counts_as_a_gain_and_a_loss_does_not(): void
    {
        $this->approveBoth($this->record($this->manifest(['tickets.read', 'tickets.write'])));
        $new = $this->record($this->manifest(['tickets.read', 'tickets.write'], ['sensitive' => true, 'approval' => true, 'inheritable' => false, 'delegable' => false]));
        $this->assertSame(1, $this->step('approve-access', $new, null, 'op-1'));
        $this->assertSame(['support' => ['tickets.write']],
            app(AccessRegister::class)->platformGains($this->glossary, ModuleAccessManifest::query()->where('fingerprint', $new)->sole()));

        $less = $this->record(self::access());
        $this->assertSame(0, $this->step('approve-access', $less, null, 'op-1'), 'weniger Rechte: sofort');
        $this->assertSame(1, $this->step('approve-access', $new, null, 'op-1'), 'die Rolle war weg, wer sie noch hat, gewinnt beim Wiedereinführen');
        PlatformAssignment::query()->where('role', 'support')->update(['state' => 'revoked', 'ended_at' => now()]);
        $this->travel(2)->seconds();
        $this->assertSame(0, $this->step('approve-access', $new, null, 'op-1'), 'niemand hat die neue Rolle');
    }

    public function test_a_functional_mark_needs_a_second_person_without_the_role(): void
    {
        $before = $this->current();
        $marked = $this->record([...$this->manifest(), 'functional_platform_roles' => ['support']]);
        $this->assertSame(1, $this->step('approve-access', $marked, null, 'op-1'));
        $this->assertSame(0, $this->step('approve-access', $marked, $this->holder, 'op-1'), 'beantragen darf auch, wer die Rolle hat (FS9 a)');
        $this->assertSame(0, $this->step('reject-access', $marked, $this->second, 'op-2'));
        $this->assertSame(0, $this->step('approve-access', $marked, $this->first, 'op-1'));
        $this->assertSame(1, $this->step('confirm-access', $marked, $this->holder, 'op-3'), 'hat die Rolle');
        $this->assertSame($before, $this->current());
        $this->assertSame(0, $this->step('confirm-access', $marked, $this->second, 'op-2'));
        $this->assertSame($marked, $this->current());
        $details = json_decode((string) DB::table('security_events')->where('action', 'ident.module.access_approved')->orderByDesc('id')->value('details'), true);
        $this->assertSame([$this->first->id, 'op-1', $this->second->id, ['support'], ['support']], [$details['requested_by'], $details['requested_operator'], $details['by'], $details['roles'], $details['marked']]);

        $this->assertSame(0, $this->step('approve-access', $this->record($this->manifest()), null, 'op-1'), 'ohne Kennzeichnung: strenger, sofort');
    }

    public function test_a_new_functional_role_with_protected_rights_needs_a_second_person(): void
    {
        $access = $this->manifest();
        $access['roles'] += ['moderation' => ['tickets.write']];
        $plain = $this->record($access);
        $release = ModuleAccessManifest::query()->where('fingerprint', $plain)->sole();
        $this->assertSame([], app(AccessRegister::class)->platformGains($this->glossary, $release), 'nicht fachlich: Vergabe mit zwei Personen (E41)');

        $new = $this->record([...$access, 'functional_platform_roles' => ['moderation']]);
        $release = ModuleAccessManifest::query()->where('fingerprint', $new)->sole();
        $this->assertSame(['moderation' => ['tickets.write']], app(AccessRegister::class)->platformGains($this->glossary, $release));
        $this->assertSame(1, $this->step('approve-access', $new, null, 'op-1'));
        $this->approveBoth($new);
        $this->assertSame($new, $this->current());
    }

    public function test_requests_end_with_time_rejection_or_another_version(): void
    {
        $new = $this->record($this->manifest(['tickets.read', 'tickets.write'], ['approval' => true]));
        $this->assertSame(0, $this->step('approve-access', $new, $this->first, 'op-1'));
        $this->assertSame(0, $this->step('reject-access', $new, $this->second, 'op-2'));
        $this->assertSame(1, $this->step('confirm-access', $new, $this->second, 'op-2'));

        $this->assertSame(0, $this->step('approve-access', $new, $this->first, 'op-1'));
        $this->approveAccess(self::access());
        $this->assertSame(1, $this->step('confirm-access', $new, $this->second, 'op-2'), 'inzwischen gilt eine andere Fassung');

        $this->travel(31)->days();
        $this->artisan('ident:platform', ['action' => 'maintain', '--operator' => 'planer'])->run();
        $this->assertSame(0, ModuleAccessManifest::query()->whereNotNull('requested_at')->count());
        $this->assertSame(0, $this->step('approve-access', $new, $this->first, 'op-1'));
        $this->first->delete();
        $this->assertSame(1, $this->step('confirm-access', $new, $this->second, 'op-2'), 'antragstellendes Konto gelöscht');
    }
}
