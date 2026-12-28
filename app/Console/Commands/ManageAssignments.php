<?php

namespace App\Console\Commands;

use App\Access\AccessChanges;
use App\Access\AssignmentReview;
use App\Access\RoleAssignments;
use App\Access\SendingSchool;
use App\Access\Staffing;
use App\Access\Transitions;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Organization;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Zuweisungen von Funktionsrollen (#36, Etappe 3), bis die gemeinsame Oberfläche kommt (E55). Nur auf schriftlichen
 * Auftrag der Schule (HI12, Auflage A6): `--order` nennt die Referenz, `--requested-by` bzw. `--approved-by` die Konten.
 *
 *     php artisan ident:assign request --org=<ID> --account=<Konto-ID> --role=pedagogy.teacher \
 *         --scope=organization:<ID> --until=2027-08-01T00:00:00Z --requested-by=<Konto-ID> --order=SCH-2026-17
 *         [--sending-org=<ID>|none]   (nur Rollen im Übertritt: abgebende Schule bzw. «none», wenn Ident sie nicht führt; #37, UT12)
 *     php artisan ident:assign approve <Zuweisung> --approved-by=<Konto-ID> --order=SCH-2026-17
 *         [--confirmation=SCH-2026-18]   (Pflicht bei Halt-, Einschränkungsrecht und Schulpräsidium, #95, C6)
 *     php artisan ident:assign reject|suspend|resume|revoke <Zuweisung> --order=…
 *     php artisan ident:assign review <Zuweisung> --reviewed-by=<Konto-ID> --order=…   (Schuljahreswechsel, E28)
 *     php artisan ident:assign due --org=<ID>             (noch zu bestätigen; protokolliert)
 *     php artisan ident:assign review-run                 (täglich: erinnern, Versäumtes sperren oder melden)
 *     php artisan ident:assign list --org=<ID> [--account=<Konto-ID>]   (mit Kürzel, wird protokolliert)
 *     php artisan ident:assign admins [--org=<ID>]        (alte Admin-Rolle ohne Zuweisung und umgekehrt, #103; ändert nichts)
 *     php artisan ident:assign prune      (Verlauf des Sperrstands und abgelaufene Zuweisungen bereinigen)
 */
final class ManageAssignments extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:assign {action : request, approve, reject, suspend, resume, revoke, review, due, review-run, list, admins, prune}
        {assignment? : ID der Zuweisung (approve, reject, suspend, resume, revoke, review)}
        {--org= : Organisation} {--account= : Konto, das die Rolle erhält} {--role= : Funktionsrolle}
        {--scope=* : Geltungsbereich typ:id (je Typ einer)} {--from= : Beginn (UTC, ISO 8601; sonst jetzt)}
        {--until= : Ende, exklusiv (UTC, ISO 8601)} {--basis= : Grundlage als Referenz (E49)}
        {--sending-org= : abgebende Schule im Übertritt, oder «none», wenn Ident sie nicht führt}
        {--requested-by= : antragstellendes Konto} {--approved-by= : genehmigendes Konto} {--reviewed-by= : bestätigendes Konto (review)}
        {--confirmation= : Referenz der schriftlichen Bestätigung der Schule «andere Person» (approve, #95)}
        {--order= : Referenz des schriftlichen Auftrags der Schule} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Funktionsrollen zuweisen, genehmigen, sperren und entziehen (nur auf schriftlichen Auftrag)';

    public function handle(RoleAssignments $assignments, AccessChanges $changes): int
    {
        $action = (string) $this->argument('action');
        if (in_array($action, ['list', 'due'], true)) {
            return $this->list($action === 'due');
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        if ($action === 'admins') {
            return $this->admins();
        }
        if ($action === 'prune') {
            $this->info('Sperrstand: '.$changes->prune().' Einträge bereinigt; Zuweisungen: '.$assignments->purge().' gelöscht; Entzüge: '
                .app(Staffing::class)->prune().' bereinigt; Übertritte: '.app(Transitions::class)->purge().' gelöscht; Admin-Rollen: '.app(Memberships::class)->reconcileOrgRoles().' nachgeführt.');

            return self::SUCCESS;
        }
        if ($action === 'review-run') {
            $r = app(AssignmentReview::class)->run((string) $this->operatorId);
            $this->info("Überprüfung: {$r['due']} offen, {$r['suspended']} gesperrt, {$r['reported']} gemeldet.");

            return self::SUCCESS;
        }
        $order = (string) $this->option('order');
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt: Referenz des schriftlichen Auftrags der Schule (1–100 Zeichen, keine Namen).');
        }
        $holders = 0;
        try {
            if (in_array($action, ['request', 'approve'], true)) {
                $holders = $this->showHolders($assignments, $action);
                if ($holders < 0) {
                    return self::INVALID;
                }
            }
            $result = match ($action) {
                'request' => $this->requestAssignment($assignments, $order),
                'approve' => $this->approveAssignment($assignments, $order),
                'reject' => $assignments->reject($this->assignment(), $order, (string) $this->operatorId),
                'suspend' => $assignments->suspend($this->assignment(), $order, (string) $this->operatorId),
                'resume' => $assignments->resume($this->assignment(), $order, (string) $this->operatorId),
                'revoke' => $assignments->revoke($this->assignment(), $order, (string) $this->operatorId),
                'review' => $assignments->review($this->assignment(), $this->account('reviewed-by'), $order, (string) $this->operatorId),
                default => null,
            };
        } catch (ProblemException $e) {
            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Organisation, Konto oder Zuweisung nicht gefunden.');
        } catch (QueryException) {
            return $this->reject('Eingabe ungültig (Datenbank hat sie abgewiesen).');   // ohne SQL-Text und Werte
        }
        if ($result === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        $this->audit("assignment.{$action}", (string) $result->organization_id, [
            'assignment_id' => $result->id, 'account_id' => $result->account_id, 'function_role' => $result->function_role,
            'state' => $result->state, 'requested_by' => $result->requested_by, 'approved_by' => $result->approved_by,
            // die abgebende Schule steht nur an der Zuweisung, nie im Protokoll (#37, UT14)
            'order' => $order, ...($action === 'review' ? ['reviewed_by' => $result->reviewed_by] : []),
            ...($action === 'approve' && $assignments->notifiable((string) $result->function_role, (string) $result->organization_id)
                ? ['confirmation' => $this->option('confirmation'), 'holders_shown' => $holders] : []),   // nur Referenz und Anzahl (C6)
        ]);
        $this->info("Zuweisung {$result->id}: {$result->state}.".($result->state === RoleAssignment::REQUESTED
            ? ' Wartet auf die Genehmigung durch eine zweite Person (approve --approved-by=…).' : ''));

        return self::SUCCESS;
    }

    /**
     * Rolle mit Halt- oder Einschränkungsrecht oder Schulpräsidium (#95, P5, C5, C6): übrige Berechtigte nur im
     * Terminal zeigen; `approve` verlangt die Referenz der schriftlichen Bestätigung der Schule, dass die genehmigende
     * Person eine andere ist. Gibt die Anzahl gezeigter Zuweisungen zurück, -1 bei fehlender Referenz.
     */
    private function showHolders(RoleAssignments $assignments, string $action): int
    {
        if ($action === 'request') {
            $role = (string) $this->option('role');
            $organizationId = $this->uuid((string) $this->option('org'));
            $except = null;
        } else {
            $assignment = $this->assignment();
            [$role, $organizationId, $except] = [(string) $assignment->function_role, (string) $assignment->organization_id, (string) $assignment->id];
        }
        if (! $assignments->notifiable($role, $organizationId)) {
            return 0;
        }
        if ($action === 'approve' && preg_match(RoleAssignments::REFERENCE, (string) $this->option('confirmation')) !== 1) {
            $this->error('--confirmation fehlt: Referenz der schriftlichen Bestätigung der Schule, dass die genehmigende Person nicht die begünstigte ist (1–100 Zeichen, keine Namen).');

            return -1;
        }
        $rows = $assignments->holders($organizationId, $except);
        $this->warn('Übrige Berechtigte (Halt, eingeschränkte Bearbeitung, Schulpräsidium) – nur zur Prüfung «andere Person», nicht weitergeben:');
        $this->table(['Konto', 'Rolle', 'Zustand'], array_map(fn (RoleAssignment $a) => [$a->account_id, $a->function_role, $a->state], $rows));

        return count($rows);
    }

    private function approveAssignment(RoleAssignments $assignments, string $order): RoleAssignment
    {
        $assignment = $this->assignment();
        $approver = $this->account('approved-by');
        // Mit Portal genehmigt eine Admin-Person nur, wer das an der Schule darf (E26); sonst bestätigt die vorgesetzte Stelle (#188)
        if ($assignment->function_role === 'org_admin' && $assignment->organization->privacy_notice_version !== null
            && ! $assignments->holdsRight((string) $assignment->organization_id, (string) $approver->id, AccessAdministration::APPROVALS_APPROVE)) {
            throw new ProblemException(422, 'invalid_approver', 'Das genehmigende Konto darf an dieser Schule nicht genehmigen. Kann es dort niemand: ident:first-admin create --assignment=<Antrag>.');
        }

        return $assignments->approve($assignment, $approver, $order, (string) $this->operatorId);
    }

    private function requestAssignment(RoleAssignments $assignments, string $order): RoleAssignment
    {
        $organization = Organization::query()->findOrFail($this->uuid((string) $this->option('org')));
        $scopes = [];
        foreach ((array) $this->option('scope') as $spec) {
            [$type, $id] = array_pad(explode(':', (string) $spec, 2), 2, '');
            if (isset($scopes[$type])) {
                throw new ProblemException(422, 'invalid_assignment', "Geltungsbereich «{$type}» doppelt: je Typ einer (R17).");
            }
            if ($type === 'transition_case') {
                throw new ProblemException(422, 'invalid_assignment', 'Eine Rolle für einen einzelnen Schulwechsel entsteht nur mit der Bestätigung im Portal (UT7, UT14).');
            }
            $scopes[$type] = $id;
        }

        return $assignments->request($organization, $this->account('account'), (string) $this->option('role'), $scopes,
            $this->time('from') ?? new DateTimeImmutable('now', new DateTimeZone('UTC')), $this->time('until'),
            is_string($this->option('basis')) && $this->option('basis') !== '' ? (string) $this->option('basis') : null,
            $this->account('requested-by'), $order, (string) $this->operatorId, sending: $this->sendingSchool());
    }

    private function sendingSchool(): ?SendingSchool
    {
        $value = $this->option('sending-org');

        return match (true) {
            ! is_string($value) || $value === '' => null,
            $value === 'none' => SendingSchool::notInIdent(),
            default => SendingSchool::in(Organization::query()->findOrFail($this->uuid($value))),
        };
    }

    private function list(bool $due): int
    {
        $org = (string) $this->option('org');
        $account = is_string($this->option('account')) ? $this->option('account') : '';
        if (! Str::isUuid($org) || ($account !== '' && ! Str::isUuid($account))) {
            return $this->reject('--org (und --account) als UUID angeben.');
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $query = RoleAssignment::query()->where('organization_id', strtolower($org))->orderBy('created_at');
        if ($account !== '') {
            $query->where('account_id', strtolower($account));
        }
        $rows = $query->get();
        if ($due) {
            $ids = array_map(fn (RoleAssignment $a) => $a->id, app(AssignmentReview::class)->due($org));
            $rows = $rows->whereIn('id', $ids)->values();
        }
        $this->table(['Zuweisung', 'Konto', 'Rolle', 'Geltungsbereiche', 'Von', 'Bis', 'Zustand'], $rows->map(fn (RoleAssignment $a) => [
            $a->id, $a->account_id, $a->function_role, json_encode(array_replace($a->scopes, array_fill_keys(array_intersect(ScopeTypes::HIDDEN, array_keys($a->scopes)), '(verborgen)'))), $a->valid_from->format('Y-m-d\TH:i\Z'),
            $a->valid_until?->format('Y-m-d\TH:i\Z') ?? '–', $a->state,
        ])->all());
        $this->audit($due ? 'assignment.due' : 'assignment.list', strtolower($org), ['account_id' => $account !== '' ? strtolower($account) : null]);   // zeigt Konto-IDs

        return self::SUCCESS;
    }

    /** Bericht statt Umstellung: Wer eine Schule verwaltet, bestätigt immer die Schule selbst (E26, E54), auch bei alten Admin-Rollen. */
    private function admins(): int
    {
        $org = is_string($this->option('org')) && $this->option('org') !== '' ? $this->option('org') : null;
        if ($org !== null && ! Str::isUuid($org)) {
            return $this->reject('--org als UUID angeben.');
        }
        $gaps = app(Memberships::class)->adminGaps($org === null ? null : strtolower($org));
        $this->audit('assignment.admins', $org === null ? null : strtolower($org), ['count' => count($gaps)]);   // zeigt Konto-IDs
        $this->table(['Organisation', 'Konto', 'Befund'], array_map(fn (array $g): array => [$g['organization_id'], $g['account_id'],
            $g['gap'] === 'role_only' ? 'Admin nur über die Zugehörigkeit, ohne Zuweisung' : 'Zuweisung ohne Admin in der Zugehörigkeit'], $gaps));
        if ($gaps !== []) {
            $this->line('Ohne Zuweisung: Die Schule vergibt «Organisations-Admin» im Portal; hat sie keine Admin-Person, mit ident:first-admin. Soll die Person nicht mehr verwalten: ident:revoke oder neu bestätigen ohne --admin.');
            $this->line('Zuweisung ohne Admin: gleicht sich bei Schulen mit Portal alle fünf Minuten an, sonst die Zuweisung mit ident:assign revoke beenden.');
        }

        return self::SUCCESS;
    }

    private function assignment(): RoleAssignment
    {
        return RoleAssignment::query()->findOrFail($this->uuid((string) $this->argument('assignment')));
    }

    private function account(string $option): Account
    {
        $value = $this->option($option);

        return Account::query()->findOrFail($this->uuid(is_string($value) ? $value : ''));
    }

    /** Nur UUIDs an die Datenbank (PostgreSQL weist anderes mit einem Fehler ab). */
    private function uuid(string $value): string
    {
        if (! Str::isUuid($value)) {
            throw new ModelNotFoundException;
        }

        return strtolower($value);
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
