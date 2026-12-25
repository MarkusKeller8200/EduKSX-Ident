<?php

namespace App\Console\Commands;

use App\Access\AccessNotices;
use App\Access\RoleAssignments;
use App\Access\Staffing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Meldeaufträge an die Schule (#95, Kachel K1 Variante V1; KONZEPT-ROLLEN HI5, HI12, EA1). Ident versendet nichts: Der
 * Betrieb meldet schriftlich an das Schulpräsidium und die übrigen Berechtigten (C7) und hält den Versand fest (C8).
 *
 *     php artisan ident:notice list [--org=<ID>] --operator=<Kürzel>   (offene Aufträge, wird protokolliert)
 *     php artisan ident:notice done <Auftrag> --dispatch=BRIEF-2026-4 --operator=<Kürzel>
 *     php artisan ident:notice check     (täglich: Mindestbesetzung prüfen, erledigte nach 30 Tagen löschen)
 *     php artisan ident:notice report    (Morgenbericht: offene Aufträge und fehlende Mindestbesetzung)
 */
final class ManageNotices extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:notice {action : list, done, check, report} {notice? : ID des Auftrags (done)}
        {--org= : nur diese Organisation (list)} {--dispatch= : Versandreferenz der schriftlichen Meldung (done)}
        {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Meldeaufträge an die Schule zum Halt- und Einschränkungsrecht anzeigen und erledigen';

    public function handle(AccessNotices $notices): int
    {
        return match ((string) $this->argument('action')) {
            'list' => $this->listOpen($notices),
            'done' => $this->markDone($notices),
            'check' => $this->check($notices),
            'report' => $this->report($notices),
            default => $this->reject('Unbekannte Aktion «'.$this->argument('action').'».'),
        };
    }

    private function listOpen(AccessNotices $notices): int
    {
        $org = $this->option('org');
        $org = is_string($org) && $org !== '' ? $org : null;
        if ($org !== null && ! Str::isUuid($org)) {
            return $this->reject('--org als UUID angeben.');
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $this->audit('access_notice.list', $org);   // zeigt Zuweisungs-IDs (wie ident:assign list)
        $this->table(['Auftrag', 'Organisation', 'Art', 'Zuweisung', 'Rolle', 'Anzahl', 'Seit'], array_map(fn (object $n) => [
            $n->id, $n->organization_id, self::label($n->kind), $n->assignment_id ?? '–', $n->function_role ?? '–',
            $n->holders ?? $n->reviews_open ?? '–', $n->created_at,
        ], $notices->open($org)));
        $this->line('Empfänger: Schulpräsidium und übrige Berechtigte der Schule (schriftlich, Kanal des Auftrags; BETRIEB.md §14).');

        return self::SUCCESS;
    }

    private function markDone(AccessNotices $notices): int
    {
        $id = $this->argument('notice');
        $dispatch = (string) $this->option('dispatch');
        if (! is_string($id) || ! Str::isUuid($id)) {
            return $this->reject('ID des Auftrags (UUID) angeben.');
        }
        if (preg_match(RoleAssignments::REFERENCE, $dispatch) !== 1) {
            return $this->reject('--dispatch fehlt: Versandreferenz der schriftlichen Meldung (1–100 Zeichen, keine Namen).');
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        if (! $notices->done($id, $dispatch, (string) $this->operatorId)) {
            return $this->reject('Kein offener Auftrag mit dieser ID.');
        }
        $this->info("Auftrag {$id} erledigt.");

        return self::SUCCESS;
    }

    private function check(AccessNotices $notices): int
    {
        $created = $notices->checkMinimumStaffing(app(Staffing::class));
        $expired = $notices->checkExpired(app(RoleAssignments::class));
        $pruned = $notices->prune();
        $this->info("Mindestbesetzung: {$created} neue Aufträge; abgelaufen: {$expired}; {$pruned} erledigte gelöscht.");

        return self::SUCCESS;
    }

    /** Morgenbericht (C8): nur Art und Anzahl je Art, keine Organisation, keine Kennungen. */
    private function report(AccessNotices $notices): int
    {
        $byKind = [];
        foreach ($notices->open() as $notice) {
            $byKind[$notice->kind] = ($byKind[$notice->kind] ?? 0) + 1;
        }
        if ($byKind === []) {
            $this->line('Keine offenen Meldeaufträge an Schulen.');

            return self::SUCCESS;
        }
        foreach ($byKind as $kind => $count) {
            Log::error('ident.access_notices.open', ['kind' => $kind, 'count' => $count]);
        }
        $this->table(['Art', 'Offen'], array_map(fn (string $k, int $c) => [self::label($k), $c], array_keys($byKind), $byKind));
        $this->warn('Schriftlich melden, dann erledigen: php artisan ident:notice list / done (docs/BETRIEB.md §14).');

        return self::SUCCESS;
    }

    private static function label(string $kind): string
    {
        return match ($kind) {
            'granted' => 'Vergabe',
            'withdrawn' => 'Sperre oder Entzug',
            'min_staffing' => 'Mindestbesetzung Halt fehlt',
            'review_due' => 'Überprüfung zum Schuljahr offen',
            'review_overdue' => 'Letzte Verwaltungs- oder Genehmigungsstelle nicht bestätigt',
            'review_escalated' => 'Plattformbetrieb: Stelle auch nach 60 Tagen nicht bestätigt',
            'module_roles' => 'Schritte aus einem Modul zu sichten',
            'module_roles_limit' => 'Höchstzahl der Aussetzungen an einem Tag erreicht',
            default => $kind,
        };
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::INVALID;
    }
}
