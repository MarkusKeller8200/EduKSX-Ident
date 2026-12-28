<?php

namespace App\Access;

use App\Models\RoleAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kennung einer Zuweisung im Token je Modul (#183, KONZEPT-ROLLEN §8m VM10). Sie ist die Zuweisungs-ID, bis in diesem Modul
 * eine einzelne Rolle daraus ausgesetzt wird: Der Sperrstand kennt nur ganze Zuweisungen. Ident entwertet darum die
 * bisherige Kennung und gibt eine neue aus; das nächste Token führt die übrigen Rollen wieder (höchstens 5 Minuten).
 *
 * Sperren, Entzüge und Herkunft gehen immer über {@see of()} bzw. {@see resolve()}: Eine Sperre der Zuweisung gilt der
 * jetzigen Kennung, und die ersetzte bleibt entwertet, bis kein Token sie mehr tragen kann.
 */
final class AssignmentTokenIds
{
    public function __construct(private readonly AccessChanges $changes) {}

    public static function of(string $assignmentId, string $module): string
    {
        return self::map([$assignmentId], $module)[strtolower($assignmentId)];
    }

    /**
     * @param  list<string>  $assignmentIds
     * @return array<string, string> Zuweisungs-ID → Kennung im Token
     */
    public static function map(array $assignmentIds, string $module): array
    {
        $ids = array_map(strtolower(...), $assignmentIds);
        /** @var array<string, string> $changed */
        $changed = $ids === [] ? [] : DB::table('assignment_token_ids')->where('module', $module)->whereIn('assignment_id', $ids)->pluck('token_id', 'assignment_id')->all();

        return array_map(strtolower(...), [...array_combine($ids, $ids), ...$changed]);
    }

    /** Zuweisungs-ID zu einer Kennung aus dem Token des Moduls; null für eine ersetzte. */
    public static function resolve(string $tokenId, string $module): ?string
    {
        $assignment = DB::table('assignment_token_ids')->where('module', $module)->where('token_id', $tokenId)->value('assignment_id');
        if (is_string($assignment)) {
            return strtolower($assignment);
        }

        return DB::table('assignment_token_ids')->where('module', $module)->where('assignment_id', $tokenId)->exists() ? null : $tokenId;
    }

    /** Bisherige Kennung entwerten, neue ausgeben. Innerhalb der Transaktion der Änderung. */
    public function rotate(RoleAssignment $assignment, string $module): void
    {
        $id = strtolower($assignment->id);
        $organizationId = strtolower($assignment->organization_id);
        $this->changes->record($organizationId, 'assignment', 'revoked', self::of($id, $module), [$module]);
        $new = (string) Str::uuid7();
        // `created_at` ist der Beginn der Zuweisung: Wann jemand die Rolle ausgesetzt hat, soll hier nicht über Jahre stehen (VM14)
        DB::table('assignment_token_ids')->updateOrInsert(['assignment_id' => $id, 'module' => $module], ['token_id' => $new, 'created_at' => $assignment->created_at ?? $assignment->valid_from]);
        if ($assignment->state === RoleAssignment::SUSPENDED) {
            $this->changes->record($organizationId, 'assignment', 'locked', $new, [$module]);   // die Sperre geht mit
        }
    }
}
