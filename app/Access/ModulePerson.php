<?php

namespace App\Access;

use App\Models\ModuleAssignment;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ReviewCycle;
use Illuminate\Support\Carbon;

/**
 * Was Ident über eine Person für ein Modul an einer Schule weiss, soweit die Vergabe im Modul es braucht (#183). Gelesen in
 * einem Zug für mehrere Personen ({@see ModulePeople}); die Regeln entscheiden allein daran.
 */
final readonly class ModulePerson
{
    /**
     * @param  bool  $member  bestätigte Zugehörigkeit zur Schule
     * @param  bool  $excluded  Lernende oder Erziehungsberechtigte (VM4, GR2)
     * @param  list<RoleAssignment>  $functions  wirksame Funktionsrollen
     * @param  array<string, list<RoleAssignment>>  $fromFunctions  Rolle des Moduls → Zuweisungen, aus denen sie stammt (auch gesperrte)
     * @param  array<string, ModuleAssignment>  $running  laufende Modulzuweisungen je Rolle
     * @param  array<string, ModuleAssignment>  $requests
     * @param  array<string, RoleSuspension>  $suspensions
     * @param  array<string, RoleSuspension>  $suspensionRequests
     * @param  array<string, true>  $traces  Prüfwerte der letzten 12 Monate
     */
    public function __construct(public string $accountId, public bool $member, public bool $locked, public bool $excluded,
        public array $functions, public array $fromFunctions, public array $running, public array $requests,
        public array $suspensions, public array $suspensionRequests, public array $traces) {}

    /**
     * Zuweisung, mit der die Person im Modul vergeben darf (VM4): eine freigegebene Funktionsrolle, selbst zugewiesen und für
     * die ganze Schule, ohne ein Leserecht auf das Sicherheitsprotokoll aus irgendeiner Funktion. Sonst null.
     */
    public function granting(ModuleScope $scope): ?RoleAssignment
    {
        $granters = AssignableRoles::granters($scope->manifest, $scope->published);
        if ($granters === [] || ! $this->member || $this->locked || $this->excluded) {
            return null;
        }
        foreach ($this->functions as $assignment) {
            foreach (CustomRole::sources($assignment->function_role, CustomRole::of($scope->access)) as $source) {
                if (AssignableRoles::readsLog($source)) {
                    return null;
                }
            }
        }

        return array_find($this->functions, fn (RoleAssignment $a): bool => in_array($a->function_role, $granters, true) && self::wholeSchool($a, $scope));
    }

    /** Genehmigende Stelle der Schule (E26), seit mindestens so vielen Tagen ohne Unterbruch (MX22)? */
    public function decides(ModuleScope $scope, int $days = 0): bool
    {
        $limit = Carbon::now()->subDays($days);

        return $this->member && ! $this->locked && array_any($this->functions, fn (RoleAssignment $a): bool => in_array($a->function_role, ReviewCycle::APPROVING_ROLES, true)
            && self::wholeSchool($a, $scope) && max($a->valid_from->getTimestamp(), $a->decided_at?->getTimestamp() ?? 0, $a->resumed_at?->getTimestamp() ?? 0) <= $limit->getTimestamp());
    }

    /** Darf sichten (VM13): genehmigende Stelle, Informationssicherheit oder Datenschutz der Schule, ohne das Recht zu vergeben. */
    public function sights(ModuleScope $scope): bool
    {
        return $this->granting($scope) === null && ($this->decides($scope) || ($this->member && ! $this->locked
            && array_any($this->functions, fn (RoleAssignment $a): bool => in_array($a->function_role, ['governance.security_officer', 'governance.data_protection_officer'], true) && self::wholeSchool($a, $scope))));
    }

    private static function wholeSchool(RoleAssignment $assignment, ModuleScope $scope): bool
    {
        return $assignment->scopes === ['organization' => strtolower($scope->organization->id)];
    }
}
