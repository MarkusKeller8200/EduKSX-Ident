<?php

namespace App\Console\Commands;

use App\Accounts\RegisterGuard;
use App\Models\Account;
use EduKSX\Core\Data\DataChanges;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Historie einer Zugehörigkeit (#13, DB-Standard A7): `php artisan ident:history <id>`. Zeigt Vorschlag, Bestätigen,
 * Ablehnen und Rollenänderungen mit Zeitpunkt (UTC), handelnder Person und Werten vorher/nachher.
 */
final class MembershipHistory extends Command
{
    protected $signature = 'ident:history {membership : ID der Zugehörigkeit}';

    protected $description = 'Historie einer Zugehörigkeit: wer wann bestätigt, abgelehnt oder Rollen geändert hat';

    private const ACTIONS = ['created' => 'angelegt', 'updated' => 'geändert', 'deleted' => 'gelöscht', 'restored' => 'wiederhergestellt'];

    public function handle(): int
    {
        // Löschregister nicht angewendet (#84, M1): keine Auskunft über womöglich wiederbelebte Personen
        if (! app(RegisterGuard::class)->applied()) {
            $this->error('Löschregister nicht angewendet: zuerst php artisan ident:deletion-register status/apply (BETRIEB.md §10).');

            return self::FAILURE;
        }
        $id = (string) $this->argument('membership');
        $rows = DB::table(DataChanges::table())->where('subject_type', 'memberships')->where('subject_id', $id)
            ->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->error("Keine Historie zur Zugehörigkeit «{$id}».");

            return self::FAILURE;
        }

        $names = Account::query()->whereKey($rows->pluck('actor_id')->filter()->unique()->all())
            ->pluck('display_name', 'id');
        $this->table(['Zeitpunkt (UTC)', 'Aktion', 'Wer', 'Quelle', 'Änderungen'], $rows->map(fn (\stdClass $r) => [
            (string) $r->occurred_at,
            self::ACTIONS[$r->action] ?? (string) $r->action,
            $this->actor($r, $names->all()),
            (string) $r->source,
            $this->changes(is_string($r->changes) ? json_decode($r->changes, true) : null),
        ])->all());

        return self::SUCCESS;
    }

    /** @param  array<string, string|null>  $names */
    private function actor(\stdClass $row, array $names): string
    {
        return match ((string) $row->actor_type) {
            'platform' => 'Plattform',
            'system' => 'System',
            default => $row->actor_id !== null
                ? trim(($names[$row->actor_id] ?? '').' ('.$row->actor_type.' '.$row->actor_id.')')
                : (string) ($row->actor_label ?? $row->actor_type),
        };
    }

    /** @param  array<string, mixed>|null  $changes */
    private function changes(?array $changes): string
    {
        if ($changes === null || $changes === []) {
            return '–';
        }
        $out = [];
        foreach ($changes as $column => $change) {
            $out[] = is_array($change)
                ? $column.': '.$this->value($change['old'] ?? null).' → '.$this->value($change['new'] ?? null)
                : $column.': geändert';
        }

        return implode("\n", $out);
    }

    private function value(mixed $value): string
    {
        if ($value === null || $value === []) {
            return '–';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $module => $roles) {
                $parts[] = is_array($roles) ? $module.':'.implode(',', $roles) : (string) $roles;
            }

            return implode(' ', $parts);
        }

        return is_bool($value) ? ($value ? 'ja' : 'nein') : (string) $value;
    }
}
