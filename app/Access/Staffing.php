<?php

namespace App\Access;

use App\Accounts\RegisterGuard;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Besetzung einer Modulrolle oder des Rechts für den Halt als Stufe (#102, #95; Architektur KONZEPT-IDENT IA8,
 * KONZEPT-ROLLEN EA6–EA8, HI5, HI6). Gezählt werden Konten, nie ausgegeben: Antwort nur «keine», «eine», «mehrere»
 * und ob in den letzten 30 Tagen jemand die Rolle bzw. das Recht verloren hat.
 *
 * Verluste stehen in `access_losses` ohne Konto (Organisation, Modul, Rolle bzw. Recht, Tag; Auflage C3). Für das
 * Recht für den Halt gilt das Modul {@see HOLD_MODULE}, denn es kommt aus der festen Vorlage des Core und gilt für
 * alle Module gleich. Abgelaufene Zuweisungen zählen zur Abfragezeit als Verlust.
 *
 * Bis 30 Tage nach der Einführung und nach dem Zurückspielen einer Sicherung fehlt der Verlauf; dann ist die Antwort
 * auf «Entzug» immer Ja (Auflage C2: im Zweifel geschlossen).
 */
final class Staffing
{
    public const HOLD = 'access.audit.hold';

    /** Modulspalte für Verluste des Rechts für den Halt. */
    public const HOLD_MODULE = '-';

    public const WINDOW_DAYS = 30;

    public function __construct(private readonly OrganizationAccess $access) {}

    /**
     * Modulrollen des Moduls, die laut freigegebenem Manifest `<ressource>.restrict_processing` geben (C1).
     *
     * @param  array<string, mixed>  $access
     * @return list<string>
     */
    public static function restrictingRoles(array $access): array
    {
        $roles = is_array($access['roles'] ?? null) ? $access['roles'] : [];
        $out = [];
        foreach ($roles as $role => $abilities) {
            foreach ((array) $abilities as $ability) {
                if (is_string($ability) && AccessManifest::restrictsProcessing($ability)) {
                    $out[] = (string) $role;
                    break;
                }
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Paare Funktionsrolle (Quelle der Zuordnung) → Modulrolle mit dem Recht der eingeschränkten Bearbeitung.
     *
     * @param  array<string, mixed>  $access
     * @return array<string, list<string>>
     */
    public static function restrictingMapping(array $access): array
    {
        $restricting = self::restrictingRoles($access);
        $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
        $out = [];
        foreach ($mapping as $source => $moduleRoles) {
            $hit = array_values(array_intersect(array_map('strval', (array) $moduleRoles), $restricting));
            if ($hit !== []) {
                sort($hit);
                $out[(string) $source] = $hit;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Stufe für Modulrollen eines Moduls.
     *
     * @param  array<string, mixed>  $access
     * @param  list<string>  $roles  bereits geprüft (nur Rollen mit dem Recht)
     * @return array{level: 'none'|'one'|'many', withdrawn_30d: bool}
     */
    public function forRoles(string $organizationId, string $module, array $access, array $roles): array
    {
        $functionRoles = [];
        foreach (self::restrictingMapping($access) as $source => $moduleRoles) {
            if (array_intersect($moduleRoles, $roles) !== []) {
                $functionRoles[] = $source;
            }
        }
        $assignments = $this->candidates($organizationId)->filter(fn (RoleAssignment $a) => array_intersect(self::sources($a, $access), $functionRoles) !== []);

        return [
            'level' => $this->level($assignments->filter(fn (RoleAssignment $a) => $this->effective($a))->pluck('account_id')->unique()->count()),
            'withdrawn_30d' => $this->withdrawn($organizationId, $module, $roles,
                $assignments->contains(fn (RoleAssignment $a) => $this->expiredRecently($a))),
        ];
    }

    /**
     * Stufe für das Recht für den Halt: Funktionsrollen der festen Vorlage des Core, nur ganze Organisation (HI6).
     *
     * @return array{level: 'none'|'one'|'many', withdrawn_30d: bool}
     */
    public function forHold(string $organizationId): array
    {
        $assignments = $this->candidates($organizationId)->filter(fn (RoleAssignment $a) => self::holdAssignment($a, $organizationId));

        return [
            'level' => $this->level($assignments->filter(fn (RoleAssignment $a) => $this->effective($a))->pluck('account_id')->unique()->count()),
            'withdrawn_30d' => $this->withdrawn($organizationId, self::HOLD_MODULE, [self::HOLD],
                $assignments->contains(fn (RoleAssignment $a) => $this->expiredRecently($a))),
        ];
    }

    /** Anzahl Konten mit wirksamem Recht für den Halt (Mindestbesetzung, HI5). */
    public function holdCount(string $organizationId): int
    {
        return $this->candidates($organizationId)
            ->filter(fn (RoleAssignment $a) => self::holdAssignment($a, $organizationId) && $this->effective($a))
            ->pluck('account_id')->unique()->count();
    }

    /** Gibt die Zuweisung das Recht für den Halt (Vorlage des Core, ganze Organisation)? */
    public static function holdAssignment(RoleAssignment $assignment, string $organizationId): bool
    {
        return AccessAdministration::grants($assignment->function_role, self::HOLD)
            && $assignment->scopes === ['organization' => strtolower($organizationId)];
    }

    /**
     * Verluste festhalten, die eine Zuweisung beim Sperren oder Entziehen verursacht. Innerhalb der Transaktion.
     */
    public function recordLossOf(RoleAssignment $assignment): void
    {
        $organizationId = strtolower((string) $assignment->organization_id);
        if (self::holdAssignment($assignment, $organizationId)) {
            $this->recordLoss($organizationId, self::HOLD_MODULE, [self::HOLD]);
        }
        foreach ($this->access->all($organizationId) as $module => $access) {
            $roles = [];
            foreach (self::restrictingMapping($access) as $source => $moduleRoles) {
                if (in_array($source, self::sources($assignment, $access), true)) {
                    $roles = [...$roles, ...$moduleRoles];
                }
            }
            if ($roles !== []) {
                $this->recordLoss($organizationId, $module, $roles);
            }
        }
    }

    /**
     * Geänderte Konfiguration einer Organisation (neue Manifest-Fassung oder veröffentlichte Zuordnung): Modulrollen mit
     * dem Recht, die eine bestehende Zuweisung dadurch verliert, gelten als Verlust (C3).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordConfigurationChange(string $organizationId, string $module, array $before, array $after): void
    {
        $roles = function (RoleAssignment $a, array $access): array {
            $hit = array_intersect_key(self::restrictingMapping($access), array_flip(self::sources($a, $access)));

            return array_merge(...array_values($hit));
        };
        $lost = [];
        foreach (RoleAssignment::query()->where('organization_id', $organizationId)->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->get(['organization_id', 'function_role'])->unique('function_role') as $assignment) {
            $lost = [...$lost, ...array_diff($roles($assignment, $before), $roles($assignment, $after))];
        }
        if ($lost !== []) {
            $this->recordLoss($organizationId, $module, array_values($lost));
        }
    }

    /**
     * Funktionsrolle der Zuweisung mit ihrer Elternkette, wie sie in der Organisation gilt.
     *
     * @param  array<string, mixed>  $access
     * @return list<string>
     */
    private static function sources(RoleAssignment $assignment, array $access): array
    {
        return CustomRole::sources($assignment->function_role, CustomRole::of($access), CustomRole::cut($access));
    }

    /** Verluste älter als das Fenster löschen (P3); gibt die Anzahl zurück. */
    public function prune(?Carbon $now = null): int
    {
        $limit = ($now ?? Carbon::now())->copy()->utc()->subDays(self::WINDOW_DAYS + 1)->toDateString();

        return DB::table('access_losses')->where('lost_on', '<', $limit)->delete();
    }

    /** @param  list<string>  $targets */
    private function recordLoss(string $organizationId, string $module, array $targets): void
    {
        $day = Carbon::now()->utc()->toDateString();   // Tag statt Zeitpunkt (Hinweis des privacy-reviewer)
        foreach (array_unique($targets) as $target) {
            DB::table('access_losses')->insertOrIgnore(['organization_id' => $organizationId, 'module' => $module,
                'target' => $target, 'lost_on' => $day]);
        }
    }

    /** @param  list<string>  $targets */
    private function withdrawn(string $organizationId, string $module, array $targets, bool $expired): bool
    {
        if ($expired || $this->historyIncomplete()) {
            return true;
        }
        $from = Carbon::now()->utc()->subDays(self::WINDOW_DAYS)->toDateString();

        return DB::table('access_losses')->where('organization_id', strtolower($organizationId))->where('module', $module)
            ->whereIn('target', $targets)->where('lost_on', '>=', $from)->exists();
    }

    /** Verlauf jünger als 30 Tage: seit Einführung oder seit dem letzten Zurückspielen einer Sicherung (C2). */
    private function historyIncomplete(): bool
    {
        $state = RegisterGuard::state();   // legt die Zeile bei Bedarf an: Beginn ist dann jetzt
        $starts = array_filter([$state->access_losses_since ?? $state->created_at, $state->register_applied_at], fn ($v) => $v !== null);
        if ($starts === []) {
            return true;
        }
        $start = max(array_map(fn ($v) => Carbon::parse((string) $v), $starts));

        return $start->greaterThan(Carbon::now()->subDays(self::WINDOW_DAYS));
    }

    /** @return Collection<int, RoleAssignment> */
    private function candidates(string $organizationId)
    {
        $from = Carbon::now()->subDays(self::WINDOW_DAYS);

        // wirksame und in den letzten 30 Tagen abgelaufene (Zustand bleibt «active»)
        return RoleAssignment::query()->where('organization_id', strtolower($organizationId))->where('state', RoleAssignment::ACTIVE)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $from))
            ->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))
            ->get();
    }

    private function effective(RoleAssignment $assignment): bool
    {
        $now = Carbon::now();

        return $assignment->state === RoleAssignment::ACTIVE && $assignment->valid_from <= $now
            && ($assignment->valid_until === null || $assignment->valid_until > $now);
    }

    private function expiredRecently(RoleAssignment $assignment): bool
    {
        return $assignment->valid_until !== null && $assignment->valid_until <= Carbon::now()
            && $assignment->valid_until >= Carbon::now()->subDays(self::WINDOW_DAYS);
    }

    /** @return 'none'|'one'|'many' */
    private function level(int $count): string
    {
        return match (true) {
            $count === 0 => 'none',
            $count === 1 => 'one',
            default => 'many',
        };
    }
}
