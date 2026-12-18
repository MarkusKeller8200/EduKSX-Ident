<?php

namespace App\Access;

use App\Models\ConnectedModule;
use App\Outbox\Outbox;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Sperr- und Versionsdienst (#36, Rollenkonzept E52, E62, R18, R38; Architektur KONZEPT-IDENT IA1–IA6): Jede Sperre,
 * Aufhebung und jeder Entzug erhöht die Sicherheitsversion der Organisation für jedes betroffene Modul um genau 1,
 * landet im Verlauf und geht sofort als `ident.access.changed` nur an dieses Modul (Auflage A10). Der Core gleicht
 * mindestens jede Minute über `GET /api/v1/access/state` ab und erkennt so eine verlorene Meldung.
 *
 * Nur technische IDs: bei `account` das `sub`, bei `assignment` die Zuweisungs-ID. Keine Gründe, keine Rollen der
 * Person, keine Namen. Aufgehobene Sperren und Entzüge fallen aus dem Verlauf, sobald kein Token sie mehr tragen kann
 * (Tokenlaufzeit plus 1 Minute, IA6, Auflage A11); danach erhält ein älteres `since` den vollständigen Stand.
 *
 * Aufrufen innerhalb der Transaktion der Änderung.
 */
final class AccessChanges
{
    public const KINDS = ['account', 'assignment', 'role', 'module'];

    public const EFFECTS = ['locked', 'unlocked', 'revoked'];

    /** Höchstzahl Einträge einer Antwort (Schema access-state). */
    public const MAX_ENTRIES = 10000;

    public function __construct(private readonly Outbox $outbox, private readonly AccessRegister $register) {}

    /**
     * Änderung festhalten und melden.
     *
     * @param  list<string>  $modules  betroffene Module (nur diese erfahren davon)
     * @return array<string, int> Modul → neue Sicherheitsversion
     */
    public function record(string $organizationId, string $kind, string $effect, string $ref, array $modules): array
    {
        if (! in_array($kind, self::KINDS, true) || ! in_array($effect, self::EFFECTS, true) || preg_match('/^[^@\s]{1,255}$/', $ref) !== 1) {
            throw new LogicException("Ungültige Änderung des Sperrstands ({$kind}/{$effect}).");
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Sperrstand nur innerhalb der Transaktion der Änderung ändern.');
        }
        $organizationId = strtolower($organizationId);
        $modules = array_values(array_unique($modules));
        sort($modules);
        $now = Carbon::now()->utc();
        $out = [];
        foreach ($modules as $module) {
            $version = $this->next($organizationId, $module, $now);
            DB::table('access_changes')->insert([
                'organization_id' => $organizationId, 'module' => $module, 'security_version' => $version,
                'kind' => $kind, 'effect' => $effect, 'ref' => $ref, 'effective_at' => $now,
            ]);
            $data = ['module' => $module, 'context' => 'organization', 'organization_id' => $organizationId,
                'security_version' => $version, 'changes' => [['kind' => $kind, 'effect' => $effect, 'id' => $ref]]];
            $this->assertEvent($data);
            $this->outbox->record('ident.access.changed', $data, null, $module);
            $out[$module] = $version;
        }

        return $out;
    }

    /**
     * Stand für ein Modul in einer Organisation nach `spec/v2/access-state`.
     *
     * @return array<string, mixed>
     */
    public function state(string $organizationId, string $module, ?int $since): array
    {
        $organizationId = strtolower($organizationId);
        $row = DB::table('access_versions')->where('organization_id', $organizationId)->where('module', $module)->first();
        $current = (int) ($row->security_version ?? 0);
        $floor = (int) ($row->floor_version ?? 0);
        $complete = $since === null || $since < $floor || $since > $current;
        $base = DB::table('access_changes')->where('organization_id', $organizationId)->where('module', $module);
        if ($complete) {
            // je Ziel die letzte Änderung; wirksam sind nur Sperren und Entzüge
            $latest = (clone $base)->selectRaw('max(security_version) as v, kind, ref')->groupBy('kind', 'ref');
            $rows = (clone $base)->joinSub($latest, 'l', fn ($j) => $j->on('access_changes.kind', '=', 'l.kind')
                ->on('access_changes.ref', '=', 'l.ref')->on('access_changes.security_version', '=', 'l.v'))
                ->whereIn('access_changes.effect', ['locked', 'revoked'])->orderBy('access_changes.security_version')
                ->limit(self::MAX_ENTRIES)->get(['access_changes.*']);
        } else {
            $rows = (clone $base)->where('security_version', '>', $since)->orderBy('security_version')->limit(self::MAX_ENTRIES)->get();
        }
        $state = [
            'context' => 'organization',
            'organization_id' => $organizationId,
            'module' => $module,
            'security_version' => $current,
            'configuration_version' => $this->configurationVersion($module),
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
        $cutoff = ($now ?? Carbon::now())->copy()->subSeconds(RoleClaim::MAX_LIFETIME + 60);
        $removed = 0;
        DB::transaction(function () use ($cutoff, &$removed) {
            $old = DB::table('access_changes')->where('effective_at', '<', $cutoff)->orderBy('id')->lockForUpdate()->get();
            foreach ($old as $r) {
                $newer = DB::table('access_changes')->where('organization_id', $r->organization_id)->where('module', $r->module)
                    ->where('kind', $r->kind)->where('ref', $r->ref)->where('security_version', '>', $r->security_version)->exists();
                if ($r->effect === 'locked' && ! $newer) {
                    continue;   // wirksame Sperre bleibt, bis sie aufgehoben oder entzogen wird
                }
                $removed += DB::table('access_changes')->where('id', $r->id)->delete();
                DB::table('access_versions')->where('organization_id', $r->organization_id)->where('module', $r->module)
                    ->where('floor_version', '<', $r->security_version)->update(['floor_version' => $r->security_version]);
            }
        });

        return $removed;
    }

    /** Version der Berechtigungskonfiguration für den Sperrstand (R30); ohne Manifest «none». */
    private function configurationVersion(string $module): string
    {
        $connected = ConnectedModule::findByKey($module);

        return ($connected === null ? null : $this->register->configurationVersion($connected)) ?? 'none';
    }

    private function next(string $organizationId, string $module, Carbon $now): int
    {
        $row = DB::table('access_versions')->where('organization_id', $organizationId)->where('module', $module)->lockForUpdate()->first();
        if ($row === null) {
            // eindeutiger Schlüssel entscheidet bei gleichzeitigem Anlegen (zwei Instanzen); danach erneut sperrend lesen
            DB::table('access_versions')->insertOrIgnore(['organization_id' => $organizationId, 'module' => $module,
                'security_version' => 0, 'floor_version' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $row = DB::table('access_versions')->where('organization_id', $organizationId)->where('module', $module)->lockForUpdate()->first();
        }
        $version = (int) $row->security_version + 1;
        DB::table('access_versions')->where('organization_id', $organizationId)->where('module', $module)
            ->update(['security_version' => $version, 'updated_at' => $now]);

        return $version;
    }

    /** @param  array<string, mixed>  $data */
    private function assertEvent(array $data): void
    {
        $event = ['specversion' => '1.0', 'id' => '01900000-0000-7000-8000-000000000000', 'source' => 'https://ident.invalid',
            'type' => 'ident.access.changed', 'time' => '2026-01-01T00:00:00Z', 'datacontenttype' => 'application/json', 'data' => $data];
        Schemas::assertValid('event', $event, 'v2');
    }
}
