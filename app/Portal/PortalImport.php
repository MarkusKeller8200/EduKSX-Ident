<?php

namespace App\Portal;

use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\Membership;
use App\Models\RoleAssignment;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rollen aus einer Liste vergeben (#186). Die Datei liest der Browser; hierher kommen nur Person, Rolle, Beginn, Ende und
 * Grundlage je Zeile, und nichts davon wird gespeichert. Es gelten dieselben Regeln wie bei der einzelnen Vergabe
 * ({@see PortalAssignments::grant()}): Die Vorschau führt jede Zeile aus und nimmt sie zurück. Gesucht wird nur unter
 * den bestätigten Mitgliedern der eigenen Schule; wer nicht dazugehört, wird gleich gemeldet, ob es ein Konto gibt
 * oder nicht (keine Aufzählung).
 */
final class PortalImport
{
    public const MAX_ROWS = 500;

    /** Schutz vor riesigen Anfragen; die Länge je Angabe prüft die Zeile und meldet sie dort. */
    public const MAX_CELL = 5000;

    private const LENGTHS = ['person' => 320, 'role' => 200, 'from' => 20, 'until' => 20, 'basis' => 100];

    public function __construct(private readonly PortalContext $context, private readonly PortalAssignments $assignments, private readonly PortalRoles $roles) {}

    /**
     * @param  list<array{person?: ?string, role?: ?string, from?: ?string, until?: ?string, basis?: ?string}>  $rows
     * @return array{applied: bool, rows: list<array{line: int, person: string, role: string, from: ?string, until: ?string, basis: string, status: string, message: string}>}
     */
    public function run(array $rows, bool $apply): array
    {
        $members = Membership::query()->where('organization_id', $this->context->organizationId())->where('status', Membership::CONFIRMED)->with('account')->get()
            ->map(fn (Membership $m): ?Account => $m->account)->filter()->values();
        $known = $this->labels();
        $out = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $person = trim((string) ($row['person'] ?? ''));
            $roleText = trim((string) ($row['role'] ?? ''));
            $role = $known[mb_strtolower($roleText)] ?? null;
            $line = ['line' => $i + 1, 'person' => $person, 'role' => $role === null ? $roleText : $this->roles->label($role, $this->context->organizationId()),
                // Rohwert, bis er als Datum gelesen ist: Sonst fehlte er in der Fehlerdatei und die Rolle gälte beim nächsten Mal unbefristet
                'from' => self::text($row['from'] ?? null), 'until' => self::text($row['until'] ?? null), 'basis' => trim((string) ($row['basis'] ?? '')), 'status' => 'error', 'message' => ''];
            $account = null;
            try {
                foreach (self::LENGTHS as $key => $length) {
                    if (mb_strlen(trim((string) ($row[$key] ?? ''))) > $length) {
                        throw new ProblemException(422, 'too_long', "Eine Angabe ist zu lang (höchstens {$length} Zeichen).");
                    }
                }
                $line['from'] = self::day($row['from'] ?? null);
                $line['until'] = self::day($row['until'] ?? null);
                $account = $this->find($members, $person);
                if ($role === null) {
                    throw new ProblemException(422, 'unknown_role', $roleText === '' ? 'Die Rolle fehlt.' : 'Diese Rolle gibt es nicht.');
                }
                $period = [$line['from'] ?? '', $line['until'] ?? '9999-12-31'];
                if (array_any($seen["{$account->id}|{$role}"] ?? [], fn (array $p): bool => $p[0] <= $period[1] && $period[0] <= $p[1])) {
                    throw new ProblemException(422, 'duplicate_row', 'Die Zeile kommt in der Liste doppelt vor.');
                }
                $seen["{$account->id}|{$role}"][] = $period;
                $line = [...$line, ...$this->grant($account, $role, $line['from'], $line['until'], $line['basis'], $apply)];
            } catch (ProblemException $e) {
                $line = [...$line, 'status' => $e->problemCode === 'already_assigned' ? 'same' : 'error', 'message' => PortalMessage::clean($e->getMessage())];
                if ($apply && $line['status'] === 'error') {   // jeder abgewiesene Versuch einzeln (VS11), ohne Angaben aus der Datei
                    $this->context->record('refused', null, ['step' => 'import', 'line' => $i + 1, 'cause' => $e->problemCode, ...($account === null ? [] : ['account_id' => $account->id])], 'denied');
                }
            } catch (StaleModel|UniqueConstraintViolationException) {
                $line = [...$line, 'status' => 'error', 'message' => 'Der Stand hat sich inzwischen geändert. Bitte die Liste nochmals prüfen.'];
            }
            $out[] = $line;
        }
        if ($apply) {
            $count = array_count_values(array_column($out, 'status'));
            $this->context->record('import.assignments', null, ['rows' => count($out), 'granted' => $count['ok'] ?? 0, 'requested' => $count['request'] ?? 0, 'refused' => $count['error'] ?? 0]);
        }

        return ['applied' => $apply, 'rows' => $out];
    }

    /** @return array{status: string, message: string} */
    private function grant(Account $account, string $role, ?string $from, ?string $until, string $basis, bool $apply): array
    {
        if ($basis !== '' && preg_match(RoleAssignments::REFERENCE, $basis) !== 1) {
            throw new ProblemException(422, 'invalid_basis', 'Die Grundlage ist nur eine Referenz ohne Leerzeichen, keine Namen und Gründe.');
        }
        DB::beginTransaction();
        try {
            $assignment = $this->assignments->grant($account, ['role' => $role, 'from' => $from, 'until' => $until, 'basis' => $basis]);
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $assignment->state === RoleAssignment::REQUESTED
            ? ['status' => 'request', 'message' => $apply ? 'Beantragt, wartet auf eine zweite Person.' : 'Wird beantragt; eine zweite Person muss genehmigen.']
            : ['status' => 'ok', 'message' => $apply ? 'Vergeben.' : 'Wird vergeben.'];
    }

    /** @param  Collection<int, Account>  $members */
    private function find(Collection $members, string $person): Account
    {
        if ($person === '') {
            throw new ProblemException(422, 'missing_person', 'Die Person fehlt.');
        }
        $key = mb_strtolower($person);
        $found = $members->filter(fn (Account $a): bool => str_contains($person, '@') ? mb_strtolower((string) $a->email) === $key : mb_strtolower(trim((string) $a->display_name)) === $key);
        if ($found->count() > 1) {
            throw new ProblemException(422, 'ambiguous_person', 'Mehrere Personen heissen so. Bitte die E-Mail-Adresse angeben oder die Rolle einzeln vergeben.');
        }

        return $found->first() ?? throw new ProblemException(422, 'unknown_person', 'Diese Person gehört nicht zu Ihrer Schule oder ist noch nicht bestätigt.');
    }

    /** @return array<string, string> Bezeichnung oder Schlüssel (klein) → Schlüssel */
    private function labels(): array
    {
        $out = [];
        foreach ($this->roles->options($this->context->organizationId()) as $option) {
            $out[mb_strtolower($option['label'])] = $option['key'];
        }
        foreach ($this->roles->options($this->context->organizationId()) as $option) {
            $out[$option['key']] = $option['key'];
        }

        return $out;
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** Datum als JJJJ-MM-TT oder wie in der Schweiz üblich als T.M.JJJJ. */
    private static function day(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/D', $value, $m) === 1) {
            $value = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ProblemException(422, 'invalid_date', 'Das Datum ist ungültig. Richtig ist zum Beispiel 31.07.2027.');
        }

        return $value;
    }
}
