<?php

namespace App\Access;

use App\Models\ConnectedModule;
use App\Outbox\Outbox;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Sperr- und Versionsdienst (#36, Rollenkonzept E52, E62, R18, R38; Architektur KONZEPT-IDENT IA1–IA6): Jede Sperre,
 * Aufhebung und jeder Entzug erhöht die Sicherheitsversion der Organisation für jedes betroffene Modul um genau 1,
 * landet im Verlauf und geht sofort als `ident.access.changed` nur an dieses Modul (Auflage A10). Der Core gleicht
 * mindestens jede Minute über `GET /api/v1/access/state` ab und erkennt so eine verlorene Meldung.
 *
 * Eine neue Berechtigungskonfiguration ({@see AccessConfigurations}) ist ebenfalls eine Änderung (`configuration`,
 * `replaced`); sie hebt keine Sperre auf (R39).
 *
 * Der Stand der Plattform (E62) ist derselbe Dienst ohne Organisation (`null`) mit eigenen Tabellen (R45).
 *
 * Nur technische IDs: bei `account` das `sub`, bei `assignment` die Zuweisungs-ID. Keine Gründe, keine Rollen der
 * Person, keine Namen. Aufgehobene Sperren und Entzüge fallen aus dem Verlauf, sobald kein Token sie mehr tragen kann
 * (Tokenlaufzeit plus 1 Minute, IA6, Auflage A11); danach erhält ein älteres `since` den vollständigen Stand.
 *
 * Aufrufen innerhalb der Transaktion der Änderung.
 */
final class AccessChanges
{
    public const KINDS = ['account', 'assignment', 'role', 'module', 'configuration'];

    public const EFFECTS = ['locked', 'unlocked', 'revoked', 'replaced'];

    /** Höchstzahl Einträge einer Antwort (Schema access-state). */
    public const MAX_ENTRIES = 10000;

    public function __construct(private readonly Outbox $outbox, private readonly OrganizationAccess $access) {}

    /**
     * Änderung festhalten und melden.
     *
     * @param  ?string  $organizationId  null = Stand der Plattform
     * @param  list<string>  $modules  betroffene Module (nur diese erfahren davon)
     * @return array<string, int> Modul → neue Sicherheitsversion
     */
    public function record(?string $organizationId, string $kind, string $effect, string $ref, array $modules): array
    {
        if (! in_array($kind, self::KINDS, true) || ! in_array($effect, self::EFFECTS, true) || ($kind === 'configuration') !== ($effect === 'replaced')
            || preg_match('/^[^@\s]{1,255}$/', $ref) !== 1) {
            throw new LogicException("Ungültige Änderung des Sperrstands ({$kind}/{$effect}).");
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Sperrstand nur innerhalb der Transaktion der Änderung ändern.');
        }
        $organizationId = $organizationId === null ? null : strtolower($organizationId);
        $modules = array_values(array_unique($modules));
        sort($modules);
        $now = Carbon::now()->utc();
        $out = [];
        foreach ($modules as $module) {
            $version = $this->next($organizationId, $module, $now);
            DB::table(self::table('changes', $organizationId))->insert([
                ...self::owner($organizationId), 'module' => $module, 'security_version' => $version,
                'kind' => $kind, 'effect' => $effect, 'ref' => $ref, 'effective_at' => $now,
            ]);
            $data = ['module' => $module, 'context' => $organizationId === null ? 'platform' : 'organization', ...self::owner($organizationId),
                'security_version' => $version, 'changes' => [['kind' => $kind, 'effect' => $effect, 'id' => $ref]]];
            $this->assertEvent($data);
            $this->outbox->record('ident.access.changed', $data, null, $module);
            $out[$module] = $version;
        }

        return $out;
    }

    /**
     * Stand für ein Modul in einer Organisation bzw. der Plattform (null) nach `spec/v2/access-state`.
     *
     * @param  bool  $released  freigegebenen Stand der Rechte beilegen (#166, IA10)
     * @return array<string, mixed>
     */
    public function state(?string $organizationId, string $module, ?int $since, bool $released = false): array
    {
        $organizationId = $organizationId === null ? null : strtolower($organizationId);
        $changes = self::table('changes', $organizationId);
        $row = DB::table(self::table('versions', $organizationId))->where([...self::owner($organizationId), 'module' => $module])->first();
        $current = (int) ($row->security_version ?? 0);
        $floor = (int) ($row->floor_version ?? 0);
        $complete = $since === null || $since < $floor || $since > $current;
        $base = DB::table($changes)->where([...self::owner($organizationId), 'module' => $module]);
        if ($complete) {
            // je Ziel die letzte Änderung; wirksam sind nur Sperren und Entzüge
            $latest = (clone $base)->selectRaw('max(security_version) as v, kind, ref')->groupBy('kind', 'ref');
            $rows = (clone $base)->joinSub($latest, 'l', fn ($j) => $j->on("{$changes}.kind", '=', 'l.kind')
                ->on("{$changes}.ref", '=', 'l.ref')->on("{$changes}.security_version", '=', 'l.v'))
                ->whereIn("{$changes}.effect", ['locked', 'revoked'])->orderBy("{$changes}.security_version")
                ->limit(self::MAX_ENTRIES + 1)->get(["{$changes}.*"]);
            if ($rows->count() > self::MAX_ENTRIES) {
                // ein abgeschnittener «vollständiger» Stand würde Sperren still verlieren: lieber Fehler, der Core bleibt beim alten Stand
                Log::error('ident.access_state.too_large', ['module' => $module, 'limit' => self::MAX_ENTRIES]);
                throw new ProblemException(503, 'state_too_large', 'Der vollständige Sperrstand ist zu gross; der Plattformbetrieb ist informiert.');
            }
        } else {
            $rows = (clone $base)->where('security_version', '>', $since)->orderBy('security_version')->limit(self::MAX_ENTRIES + 1)->get();
            if ($rows->count() > self::MAX_ENTRIES) {
                // Teilstand: Version des letzten gelieferten Eintrags, damit der Core ab dort weiter abholt
                $rows = $rows->take(self::MAX_ENTRIES);
                $current = (int) $rows->max('security_version');
            }
        }
        $configuration = $this->configuration($organizationId, $module);
        $state = [
            'context' => $organizationId === null ? 'platform' : 'organization',
            ...self::owner($organizationId),
            'module' => $module,
            'security_version' => $current,
            'configuration_version' => $configuration['version'],
            'generated_at' => Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'complete' => $complete,
            'entries' => $rows->map(fn (object $r) => [
                'kind' => (string) $r->kind, 'effect' => (string) $r->effect, 'id' => (string) $r->ref,
                'security_version' => (int) $r->security_version,
                'effective_at' => Carbon::parse((string) $r->effective_at)->utc()->format('Y-m-d\TH:i:s\Z'),
            ])->values()->all(),
        ];
        if (! $complete) {
            $state['since'] = $since;
        }
        if ($released) {
            // leere Gruppen als Objekt, nicht als Liste
            $state['released'] = ['roles' => (object) array_map(fn (array $abilities): object => (object) $abilities, $configuration['released']),
                ...($configuration['assignable'] === null ? [] : ['assignable_roles' => $configuration['assignable']])];
        }

        return $state;
    }

    /**
     * Verlauf bereinigen (IA6, A11): aufgehobene Sperren, Entzüge und alles, was durch eine spätere Änderung desselben
     * Ziels überholt ist, sobald kein Token es mehr tragen kann. Hebt die Untergrenze des lückenlosen Verlaufs an.
     *
     * @return int entfernte Einträge
     */
    public function prune(?Carbon $now = null): int
    {
        return $this->pruneTables(['organization_id', 'module'], 'access_changes', 'access_versions', $now)
            + $this->pruneTables(['module'], 'platform_access_changes', 'platform_access_versions', $now);
    }

    /** @param  list<string>  $owner  Spalten, die einen Stand bezeichnen */
    private function pruneTables(array $owner, string $changes, string $versions, ?Carbon $now): int
    {
        $cutoff = ($now ?? Carbon::now())->copy()->subSeconds(RoleClaim::MAX_LIFETIME + 60);
        $removed = 0;
        // je Block eine Transaktion; wirksame Sperren (letzter Eintrag ihres Ziels ist «locked») gar nicht erst laden
        $lastId = 0;
        do {
            $batch = DB::transaction(function () use ($owner, $changes, $versions, $cutoff, &$lastId, &$removed): int {
                $old = DB::table("{$changes} as c")->where('c.effective_at', '<', $cutoff)->where('c.id', '>', $lastId)
                    ->where(fn ($q) => $q->where('c.effect', '!=', 'locked')->orWhereExists(fn ($n) => $n->from("{$changes} as n")
                        ->whereColumn(array_map(fn (string $column): array => ["n.{$column}", '=', "c.{$column}"], $owner))
                        ->whereColumn('n.kind', 'c.kind')->whereColumn('n.ref', 'c.ref')->whereColumn('n.security_version', '>', 'c.security_version')))
                    ->orderBy('c.id')->limit(500)->lockForUpdate()->get(['c.id', 'c.security_version', ...array_map(fn (string $column): string => "c.{$column}", $owner)]);
                $floors = [];
                foreach ($old as $r) {
                    $lastId = max($lastId, (int) $r->id);
                    $key = implode('|', array_map(fn (string $column): string => (string) $r->{$column}, $owner));
                    $floors[$key] = max($floors[$key] ?? 0, (int) $r->security_version);
                }
                $removed += DB::table($changes)->whereIn('id', $old->pluck('id')->all())->delete();
                ksort($floors);
                foreach ($floors as $key => $version) {
                    DB::table($versions)->where(array_combine($owner, explode('|', (string) $key)))
                        ->where('floor_version', '<', $version)->update(['floor_version' => $version]);
                }

                return $old->count();
            });
        } while ($batch === 500);

        return $removed;
    }

    /**
     * Version der Berechtigungskonfiguration für den Sperrstand (R30; ohne Manifest «none») und der freigegebene Stand
     * dazu, beides aus demselben Lesevorgang (#166, FS2).
     *
     * @return array{version: string, released: array<string, array<string, string>>, assignable: list<string>|null} assignable: null, solange das Modul die Angabe nicht kennt (#183, VM20)
     */
    private function configuration(?string $organizationId, string $module): array
    {
        $connected = ConnectedModule::findByKey($module);
        if ($connected !== null && $organizationId !== null) {
            $snapshot = $this->access->snapshot($connected, $organizationId);

            return ['version' => $snapshot['version'] ?? 'none', 'released' => $snapshot['released'] ?? [],
                'assignable' => AssignableRoles::shown($snapshot['access'] ?? null) ? $snapshot['assignable'] ?? [] : null];
        }
        // Plattformrollen stehen nur im Manifest; keine Schule passt sie an (R45)
        $manifest = $connected === null ? null : app(AccessRegister::class)->current($connected);

        return $manifest === null ? ['version' => 'none', 'released' => [], 'assignable' => null]
            : ['version' => $manifest->fingerprint, 'released' => OrganizationAccess::releasedPlatform($manifest->access), 'assignable' => null];
    }

    private function next(?string $organizationId, string $module, Carbon $now): int
    {
        $version = $this->hold($organizationId, $module) + 1;
        DB::table(self::table('versions', $organizationId))->where([...self::owner($organizationId), 'module' => $module])
            ->update(['security_version' => $version, 'updated_at' => $now]);

        return $version;
    }

    /** Stand bis zum Ende der Transaktion sperren; gibt die aktuelle Sicherheitsversion zurück. */
    public function hold(?string $organizationId, string $module): int
    {
        $table = self::table('versions', $organizationId);
        $key = [...self::owner($organizationId), 'module' => $module];
        $row = DB::table($table)->where($key)->lockForUpdate()->first();
        if ($row === null) {
            // eindeutiger Schlüssel entscheidet bei gleichzeitigem Anlegen (zwei Instanzen); danach erneut sperrend lesen
            $now = Carbon::now()->utc();
            DB::table($table)->insertOrIgnore([...$key, 'security_version' => 0, 'floor_version' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $row = DB::table($table)->where($key)->lockForUpdate()->first();
            if ($row === null) {
                throw new LogicException('Sicherheitsversion konnte nicht angelegt werden.');
            }
        }

        return (int) $row->security_version;
    }

    /** @param  'versions'|'changes'  $kind */
    private static function table(string $kind, ?string $organizationId): string
    {
        return ($organizationId === null ? 'platform_access_' : 'access_').$kind;
    }

    /** @return array{organization_id?: string} */
    private static function owner(?string $organizationId): array
    {
        return $organizationId === null ? [] : ['organization_id' => $organizationId];
    }

    /** @param  array<string, mixed>  $data */
    private function assertEvent(array $data): void
    {
        $event = ['specversion' => '1.0', 'id' => '01900000-0000-7000-8000-000000000000', 'source' => 'https://ident.invalid',
            'type' => 'ident.access.changed', 'time' => '2026-01-01T00:00:00Z', 'datacontenttype' => 'application/json', 'data' => $data];
        Schemas::assertValid('event', $event, 'v2');
    }
}
