<?php

namespace App\Console\Commands;

use App\Access\AccessChanges;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\Organization;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Problem\ProblemException;
use Exception;
use Illuminate\Console\Command;

/**
 * Zuweisungen von Funktionsrollen (#36, Etappe 3), bis die gemeinsame Oberfläche kommt (E55). Nur auf schriftlichen
 * Auftrag der Schule (HI12, Auflage A6): `--order` nennt die Referenz, `--requested-by` bzw. `--approved-by` die Konten.
 *
 *     php artisan ident:assign request --org=<ID> --account=<Konto-ID> --role=pedagogy.teacher \
 *         --scope=organization:<ID> --until=2027-08-01T00:00:00Z --requested-by=<Konto-ID> --order=SCH-2026-17
 *     php artisan ident:assign approve <Zuweisung> --approved-by=<Konto-ID> --order=SCH-2026-17
 *     php artisan ident:assign reject|suspend|resume|revoke <Zuweisung> --order=…
 *     php artisan ident:assign list --org=<ID> [--account=<Konto-ID>]
 *     php artisan ident:assign prune      (Verlauf des Sperrstands und abgelaufene Zuweisungen bereinigen)
 */
final class ManageAssignments extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:assign {action : request, approve, reject, suspend, resume, revoke, list, prune}
        {assignment? : ID der Zuweisung (approve, reject, suspend, resume, revoke)}
        {--org= : Organisation} {--account= : Konto, das die Rolle erhält} {--role= : Funktionsrolle}
        {--scope=* : Geltungsbereich typ:id (je Typ einer)} {--from= : Beginn (UTC, ISO 8601; sonst jetzt)}
        {--until= : Ende, exklusiv (UTC, ISO 8601)} {--basis= : Grundlage als Referenz (E49)}
        {--requested-by= : antragstellendes Konto} {--approved-by= : genehmigendes Konto}
        {--order= : Referenz des schriftlichen Auftrags der Schule} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Funktionsrollen zuweisen, genehmigen, sperren und entziehen (nur auf schriftlichen Auftrag)';

    public function handle(RoleAssignments $assignments, AccessChanges $changes): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            return $this->list();
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        if ($action === 'prune') {
            $this->info('Sperrstand: '.$changes->prune().' Einträge bereinigt; Zuweisungen: '.$assignments->purge().' gelöscht.');

            return self::SUCCESS;
        }
        $order = (string) $this->option('order');
        if (preg_match('/^[A-Za-z0-9._\/-]{1,100}$/', $order) !== 1) {
            return $this->reject('--order fehlt: Referenz des schriftlichen Auftrags der Schule (1–100 Zeichen, keine Namen).');
        }
        try {
            $result = match ($action) {
                'request' => $this->requestAssignment($assignments, $order),
                'approve' => $assignments->approve($this->assignment(), $this->account('approved-by'), $order, (string) $this->operatorId),
                'reject' => $assignments->reject($this->assignment(), $order, (string) $this->operatorId),
                'suspend' => $assignments->suspend($this->assignment(), $order, (string) $this->operatorId),
                'resume' => $assignments->resume($this->assignment(), $order, (string) $this->operatorId),
                'revoke' => $assignments->revoke($this->assignment(), $order, (string) $this->operatorId),
                default => null,
            };
        } catch (ProblemException $e) {
            return $this->reject($e->getMessage());
        } catch (Exception $e) {
            return $this->reject('Eingabe ungültig: '.$e->getMessage());
        }
        if ($result === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        $this->audit("assignment.{$action}", (string) $result->organization_id, [
            'assignment_id' => $result->id, 'account_id' => $result->account_id, 'function_role' => $result->function_role,
            'state' => $result->state, 'requested_by' => $result->requested_by, 'approved_by' => $result->approved_by,
            'order' => $order,
        ]);
        $this->info("Zuweisung {$result->id}: {$result->state}.".($result->state === RoleAssignment::REQUESTED
            ? ' Wartet auf die Genehmigung durch eine zweite Person (approve --approved-by=…).' : ''));

        return self::SUCCESS;
    }

    private function requestAssignment(RoleAssignments $assignments, string $order): RoleAssignment
    {
        $organization = Organization::query()->findOrFail((string) $this->option('org'));
        $scopes = [];
        foreach ((array) $this->option('scope') as $spec) {
            [$type, $id] = array_pad(explode(':', (string) $spec, 2), 2, '');
            if (isset($scopes[$type])) {
                throw new ProblemException(422, 'invalid_assignment', "Geltungsbereich «{$type}» doppelt: je Typ einer (R17).");
            }
            $scopes[$type] = $id;
        }

        return $assignments->request($organization, $this->account('account'), (string) $this->option('role'), $scopes,
            $this->time('from') ?? new DateTimeImmutable('now', new DateTimeZone('UTC')), $this->time('until'),
            is_string($this->option('basis')) && $this->option('basis') !== '' ? (string) $this->option('basis') : null,
            $this->account('requested-by'), $order, (string) $this->operatorId);
    }

    private function list(): int
    {
        $query = RoleAssignment::query()->where('organization_id', (string) $this->option('org'))->orderBy('created_at');
        if (is_string($this->option('account')) && $this->option('account') !== '') {
            $query->where('account_id', $this->option('account'));
        }
        $this->table(['Zuweisung', 'Konto', 'Rolle', 'Geltungsbereiche', 'Von', 'Bis', 'Zustand'], $query->get()->map(fn (RoleAssignment $a) => [
            $a->id, $a->account_id, $a->function_role, json_encode($a->scopes), $a->valid_from->format('Y-m-d\TH:i\Z'),
            $a->valid_until?->format('Y-m-d\TH:i\Z') ?? '–', $a->state,
        ])->all());

        return self::SUCCESS;
    }

    private function assignment(): RoleAssignment
    {
        return RoleAssignment::query()->findOrFail((string) $this->argument('assignment'));
    }

    private function account(string $option): Account
    {
        return Account::query()->findOrFail((string) $this->option($option));
    }

    private function time(string $option): ?DateTimeImmutable
    {
        $value = $this->option($option);
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?Z$/', $value) !== 1) {
            throw new ProblemException(422, 'invalid_assignment', "--{$option} in UTC angeben, z. B. 2027-08-01T00:00:00Z.");
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
