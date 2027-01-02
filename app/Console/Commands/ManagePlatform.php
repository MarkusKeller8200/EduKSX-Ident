<?php

namespace App\Console\Commands;

use App\Access\AccessRegister;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use App\Portal\OperatorAccess;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Problem\ProblemException;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Plattformrollen je Modul (#36 T8; E41, E88), bis die gemeinsame Oberfläche kommt (E55). `--by` ist das Konto der
 * Person, die den Schritt verantwortet, `--operator` ihr Betreiberkürzel.
 *
 *     php artisan ident:platform request --module=registry --account=<Konto-ID> --role=platform_admin \
 *         --until=2027-06-30T00:00:00Z --by=<Konto-ID> --order=BETR-2026-4
 *     php artisan ident:platform approve <Zuweisung> --by=<Konto-ID> --order=…   (andere Person, anderes Kürzel)
 *     php artisan ident:platform grant --module=glossary --account=… --role=moderation --until=… --by=… --order=…   (E88)
 *     php artisan ident:platform sight|review|resume <Zuweisung> --by=<Konto-ID> --order=…
 *     php artisan ident:platform reject|suspend|revoke <Zuweisung> --order=…
 *     php artisan ident:platform list [--module=<Modul>]   (protokolliert)
 *     php artisan ident:platform maintain                  (täglich)
 */
final class ManagePlatform extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:platform {action : request, approve, grant, sight, review, reject, suspend, resume, revoke, list, maintain}
        {assignment? : ID der Zuweisung}
        {--module= : Modulschlüssel} {--account= : Konto, das die Rolle erhält} {--role= : Plattformrolle laut Manifest}
        {--until= : Ende, exklusiv (UTC, ISO 8601; höchstens 12 Monate)} {--by= : Konto der verantwortlichen Person}
        {--order= : Referenz des Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Plattformrollen beantragen, bestätigen, sichten, überprüfen, sperren und entziehen';

    public function handle(PlatformAssignments $platform): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $action = (string) $this->argument('action');
        if ($action === 'maintain') {
            return $this->maintain($platform);
        }
        $order = (string) $this->option('order');
        if ($action !== 'list' && preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt: Referenz des Auftrags (1–100 Zeichen, keine Namen).');
        }
        $operator = (string) $this->operatorId;
        try {
            if ($action === 'list') {
                return $this->list();
            }
            $result = match ($action) {
                'request' => $platform->request($this->module(), $this->account('account'), (string) $this->option('role'), $this->until(), $this->account('by'), $order, $operator),
                'grant' => $platform->grant($this->module(), $this->account('account'), (string) $this->option('role'), $this->until(), $this->account('by'), $order, $operator),
                'approve' => $platform->approve($this->assignment(), $this->account('by'), $order, $operator),
                'sight' => $platform->sight($this->assignment(), $this->account('by'), $order, $operator),
                'review' => $platform->review($this->assignment(), $this->account('by'), $order, $operator),
                'resume' => $platform->resume($this->assignment(), $this->account('by'), $order, $operator),
                'reject' => $platform->reject($this->assignment(), $order, $operator),
                'suspend' => $platform->suspend($this->assignment(), $order, $operator),
                'revoke' => $platform->revoke($this->assignment(), $order, $operator),
                default => null,
            };
        } catch (ProblemException $e) {
            $this->audit("platform_role.{$action}", null, ['assignment_id' => $this->id($this->argument('assignment')),
                'account_id' => $this->id($this->option('account')), 'by' => $this->id($this->option('by')), 'result' => 'denied', 'cause' => $e->problemCode, 'order' => $order]);

            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Modul, Konto oder Zuweisung nicht gefunden.');
        } catch (QueryException) {
            return $this->reject('Eingabe ungültig (Datenbank hat sie abgewiesen).');   // ohne SQL-Text und Werte
        }
        if ($result === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        $by = $this->option('by');
        $this->audit("platform_role.{$action}", null, ['assignment_id' => $result->id, 'module' => $result->module->module_key, 'account_id' => $result->account_id,
            'role' => $result->role, 'tier' => $result->tier, 'state' => $result->state, 'by' => is_string($by) && $by !== '' ? strtolower($by) : null, 'order' => $order]);
        $this->info("Plattformrolle {$result->id}: {$result->state}.".match (true) {
            $result->state === RoleAssignment::REQUESTED => ' Wartet auf die zweite Person (approve, anderes Konto und anderes Kürzel).',
            $action === 'grant' => ' Wirksam; der Plattformbetrieb sichtet nach (sight).',
            default => '',
        });

        return self::SUCCESS;
    }

    private function maintain(PlatformAssignments $platform): int
    {
        $r = $platform->run((string) $this->operatorId);
        $deleted = $platform->purge();
        OperatorAccess::expire((string) $this->operatorId);
        OperatorAccess::purge();   // beendete Zugänge zum Betreiberbereich (#188)
        app(AccessRegister::class)->expire();   // Anträge auf neue Plattformrechte (#173)
        // Morgenbericht: nur Anzahlen, keine Kennungen
        $open = array_filter(['last' => $r['last'], 'requests' => $r['requests'], 'unsighted' => $r['unsighted'], 'reviews' => $r['reviews'], 'suspended' => $r['suspended']]);
        if ($open !== []) {
            Log::error('ident.platform_roles.open', $open);
        }
        $this->info("Plattformrollen: {$r['requests']} Anträge offen, {$r['unsighted']} zu sichten, {$r['reviews']} zu überprüfen, {$r['last']} letzte Rechteverwaltung ohne Überprüfung; "
            ."{$r['suspended']} gesperrt, {$r['expired']} Anträge verfallen, {$deleted} gelöscht.");

        return self::SUCCESS;
    }

    private function list(): int
    {
        $module = $this->option('module') !== null ? $this->module() : null;
        $rows = PlatformAssignment::query()->with('module')->when($module !== null, fn ($q) => $q->where('module_id', $module?->id))
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->orderBy('module_id')->orderBy('created_at')->get();
        $this->audit('platform_role.list', null, ['module' => $module?->module_key, 'count' => $rows->count()]);   // zeigt Konto-IDs
        $this->table(['Zuweisung', 'Modul', 'Konto', 'Rolle', 'Stufe', 'Zustand', 'Bis', 'Überprüfen bis', 'Gesichtet'], $rows->map(fn (PlatformAssignment $a) => [
            $a->id, $a->module->module_key, $a->account_id, $a->role, $a->tier, $a->state, $a->valid_until->format('Y-m-d\TH:i\Z'),
            PlatformAssignments::reviewDue($a)?->format('Y-m-d') ?? '–', $a->tier === PlatformAssignment::STANDARD ? '–' : ($a->sighted_at === null ? 'nein' : 'ja'),
        ])->all());

        return self::SUCCESS;
    }

    private function module(): ConnectedModule
    {
        return ConnectedModule::findByKey((string) $this->option('module')) ?? throw new ModelNotFoundException;
    }

    private function assignment(): PlatformAssignment
    {
        return PlatformAssignment::query()->findOrFail($this->uuid($this->argument('assignment')));
    }

    private function account(string $option): Account
    {
        return Account::query()->findOrFail($this->uuid($this->option($option)));
    }

    /** Nur eine UUID gelangt ins Protokoll, nie freier Text. */
    private function id(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    /** Nur UUIDs an die Datenbank (PostgreSQL weist anderes mit einem Fehler ab). */
    private function uuid(mixed $value): string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : throw new ModelNotFoundException;
    }

    private function until(): DateTimeImmutable
    {
        $value = $this->option('until');
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?Z$/', $value) !== 1) {
            throw new ProblemException(422, 'invalid_assignment', '--until in UTC angeben, z. B. 2027-06-30T00:00:00Z (Plattformrollen sind immer befristet).');
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            throw new ProblemException(422, 'invalid_assignment', '--until ist kein gültiges Datum.');
        }
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
