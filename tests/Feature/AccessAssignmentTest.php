<?php

namespace Tests\Feature;

use App\Access\AccountAccess;
use App\Access\RoleAssignments;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleFixtures;
use Tests\TestCase;

/** Herkunft einer Zuweisung für ein Modul (#36 T5, E53; KONZEPT-IDENT IA1, IA2, IA4). Nur erfundene Daten. */
final class AccessAssignmentTest extends TestCase
{
    use RefreshDatabase;
    use RoleFixtures;

    private const SCOPE = 'ident:access.assignments';

    private function url(string $assignment, ?string $organization = null): string
    {
        return '/api/v1/access/assignments/'.strtolower($assignment).'?organization_id='.strtolower($organization ?? (string) $this->schuleA->id);
    }

    public function test_origin_matches_the_schema_and_names_only_what_the_module_needs(): void
    {
        $token = $this->moduleInstance('origin-a', self::SCOPE, $this->schuleA);
        $by = $this->person('300', $this->schuleA);
        $approver = $this->person('301', $this->schuleA);
        $clerk = $this->person('302', $this->schuleA);
        $assignment = $this->grant($clerk, 'administration.clerk', $by, null, null, new DateTimeImmutable('+30 days'));
        app(RoleAssignments::class)->approve($assignment, $approver, 'SCH-2026-20', 'test-op');

        $response = $this->getJson($this->url($assignment->id), ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $origin = $response->json();
        $this->assertSame([], Schemas::errors('access-assignment', $origin, 'v2'));
        $this->assertSame(['active', '302', 'administration.clerk'], [$origin['state'], $origin['actor']['subject'], $origin['function_role']]);
        $this->assertSame([['role' => 'exporter', 'inherited' => false, 'source_role' => 'administration.clerk']], $origin['entries']);
        $this->assertSame(strtolower((string) $assignment->id), $origin['approval']['reference']);
        foreach (['SCH-2026-20', 'test-op', (string) $by->id, (string) $approver->id] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), 'keine Auftragsreferenz, keine weiteren Konten (A3)');
        }

        $log = DB::table(SecurityLog::table())->where('action', 'ident.access_assignment')->sole();
        $this->assertStringContainsString(strtolower((string) $assignment->id), (string) json_encode($log));
        $this->assertStringNotContainsString('administration.clerk', (string) json_encode($log), 'IA4: ohne Rolle');
    }

    public function test_state_follows_lock_expiry_and_revocation(): void
    {
        $token = $this->moduleInstance('origin-b', self::SCOPE, $this->schuleA);
        $by = $this->person('310', $this->schuleA);
        $teacher = $this->person('311', $this->schuleA);
        $assignment = $this->grant($teacher, 'pedagogy.teacher', $by, null, null, new DateTimeImmutable('+1 day'));
        $get = fn () => $this->getJson($this->url($assignment->id), ['Authorization' => "Bearer {$token}"]);
        $state = fn () => $get()->assertOk()->json('state');
        $assignments = app(RoleAssignments::class);

        $this->assertSame('active', $state());
        $assignments->suspend($assignment, 'SCH-2026-21', 'test-op');
        $this->assertSame('locked', $state());
        $assignments->resume($assignment, 'SCH-2026-21', 'test-op');
        DB::transaction(fn () => app(AccountAccess::class)->lock($teacher, 'deactivated'));
        $this->assertSame('locked', $state(), 'gesperrtes Konto');
        Carbon::setTestNow(Carbon::now()->addDays(2)->startOfSecond());
        // beendet geht vor gesperrt, wie im Core (IA16): nur Zustand und Ende, nie Person, Rolle oder Geltungsbereich
        $short = ['organization_id' => strtolower((string) $this->schuleA->id), 'module' => 'glossary', 'assignment' => strtolower((string) $assignment->id)];
        $this->assertSame([...$short, 'state' => 'expired', 'ended_at' => $assignment->refresh()->valid_until?->utc()->format('Y-m-d\TH:i:s\Z')], $get()->assertOk()->json());
        $until = $assignment->valid_until;
        $assignments->revoke($assignment, 'SCH-2026-21', 'test-op');
        $this->assertSame('expired', $state(), 'ein Entzug nach dem Ablauf ändert nichts');
        Carbon::setTestNow($until?->copy()->addDays(30)->addSecond());
        $get()->assertNotFound();   // die Frist beginnt nicht neu

        // vor dem Ablauf entzogen
        $now = Carbon::now()->startOfSecond();
        $assignment->forceFill(['valid_until' => $now->copy()->addDay(), 'ended_at' => $now])->save();
        $this->assertSame([...$short, 'state' => 'revoked', 'ended_at' => $now->copy()->utc()->format('Y-m-d\TH:i:s\Z')], $get()->assertOk()->json());

        // höchstens 30 Tage lang, danach wie unbekannt
        Carbon::setTestNow($now->copy()->addDays(30));
        $this->assertSame('revoked', $state());
        Carbon::setTestNow($now->copy()->addDays(30)->addSecond());
        $get()->assertNotFound();
        Carbon::setTestNow($now->copy()->addDays(3));
        $assignment->forceFill(['valid_from' => $now->copy()->addDay(), 'valid_until' => $now->copy()->addDays(9)])->save();
        $get()->assertNotFound();   // vor dem Beginn entzogen: nie wirksam
        Carbon::setTestNow();
    }

    public function test_everything_else_is_the_same_not_found(): void
    {
        $token = $this->moduleInstance('origin-c', self::SCOPE, $this->schuleA);
        $by = $this->person('320', $this->schuleA, $this->schuleB);
        $teacher = $this->person('321', $this->schuleA, $this->schuleB);
        $foreign = $this->grant($teacher, 'pedagogy.teacher', $by, null, $this->schuleB);
        $own = $this->grant($teacher, 'pedagogy.teacher', $by);
        $requested = $this->grant($teacher, 'administration.clerk', $by, null, null, new DateTimeImmutable('+30 days'));
        $unrelated = $this->grant($teacher, 'pedagogy.short_term_substitute', $by, null, null, new DateTimeImmutable('+30 days'));
        $headers = ['Authorization' => "Bearer {$token}"];
        $bodies = [];
        foreach ([
            $this->url($foreign->id), $this->url($foreign->id, (string) $this->schuleB->id), $this->url($own->id, (string) $this->schuleB->id),
            $this->url($requested->id), $this->url($unrelated->id), $this->url('0193a1b2-0000-7000-8000-00000000dead'),
        ] as $url) {
            $body = $this->getJson($url, $headers)->assertNotFound()->json();
            unset($body['request_id'], $body['instance']);
            $bodies[] = $body;
        }
        $this->assertCount(1, array_unique($bodies, SORT_REGULAR), 'nicht unterscheidbar (IA1)');
        $this->assertSame(6, DB::table(SecurityLog::table())->where('action', 'ident.access_assignment')->count(), 'auch abgewiesene Abrufe (IA4)');

        $this->getJson('/api/v1/access/assignments/'.strtoupper((string) $own->id).'?organization_id='.$this->schuleA->id, $headers)->assertUnprocessable();
        $this->getJson('/api/v1/access/assignments/'.$own->id, $headers)->assertUnprocessable();
        $this->getJson($this->url($own->id))->assertUnauthorized();
        $other = $this->moduleInstance('origin-d', 'ident:access.state', $this->schuleA);
        $this->getJson($this->url($own->id), ['Authorization' => "Bearer {$other}"])->assertForbidden();

        config(['ident.access_assignments.per_minute' => 1]);
        $this->getJson($this->url($own->id), $headers)->assertTooManyRequests();
    }

    public function test_scope_ids_fit_the_contract(): void
    {
        $by = $this->person('330', $this->schuleA);
        $teacher = $this->person('331', $this->schuleA);
        $this->assertSame(RoleAssignment::ACTIVE, $this->grant($teacher, 'pedagogy.teacher', $by, ['class' => str_repeat('k', 100)], null, new DateTimeImmutable('+30 days'))->state);
        $this->expectException(ProblemException::class);
        $this->grant($teacher, 'pedagogy.teacher', $by, ['class' => str_repeat('k', 101)], null, new DateTimeImmutable('+30 days'));
    }
}
