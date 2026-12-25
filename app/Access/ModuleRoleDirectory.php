<?php

namespace App\Access;

use App\Models\ModuleAssignment;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Antwort für die Seite der Vergabe im Modul (#183, KONZEPT-ROLLEN §8m VM8; Form: `RoleAssignmentsData` aus EduKSX-UI, ohne
 * Namen und Bezeichnungen, die das Modul selbst hat): je Person die Rollen dieses Moduls mit Herkunft, Gültigkeit, Zustand
 * und möglichen Schritten.
 *
 * Nie enthalten: Funktionsrollen, Bereiche, Gründe, handelnde Personen, Sperren und Verlauf. Wen Ident nicht kennt, wer der
 * Schule nicht angehört und wer im Modul keine Rolle erhalten kann (Lernende), sieht gleich aus: ohne Rollen, ohne Schritte.
 */
final class ModuleRoleDirectory
{
    public function __construct(private readonly ModulePeople $people, private readonly ModuleRoles $roles) {}

    /**
     * @param  array<string, ?string>  $subjects  Kennung aus dem Modul → Konto-ID oder null
     * @return array<string, mixed>|null null, wenn die handelnde Person nicht vergeben darf
     */
    public function for(ModuleScope $scope, ?string $actorId, array $subjects): ?array
    {
        if ($actorId === null) {
            return null;
        }
        $people = $this->people->load($scope, [$actorId, ...array_values(array_filter($subjects))]);
        $actor = $people[strtolower($actorId)];
        if ($actor->granting($scope) === null) {
            return null;
        }
        $facts = $this->roles->facts($scope, $actor->accountId);
        $out = [];
        foreach ($subjects as $subject => $accountId) {
            $person = $accountId === null ? null : $people[strtolower($accountId)];
            $out[] = ['id' => (string) $subject, 'self' => $person !== null && $person->accountId === $actor->accountId,
                ...($person === null || ! $person->member || $person->excluded ? ['roles' => [], 'assignable' => []] : $this->person($scope, $actor, $person, $facts))];
        }

        return ['organization' => strtolower($scope->organization->id), 'people' => $out,
            'assignable_roles' => array_map(fn (string $role): array => ['role' => $role, 'second_person' => $scope->needsSecond($role)], $scope->assignable()),
            'review_pending' => $facts->reviewPending, 'limits' => ModuleRoles::limits()];
    }

    /** @return array{roles: list<array<string, mixed>>, assignable: list<string>} */
    private function person(ModuleScope $scope, ModulePerson $actor, ModulePerson $person, GranterFacts $facts): array
    {
        $possible = function (string $action, string $role) use ($scope, $actor, $person, $facts): bool {
            try {
                $this->roles->decide($action, $scope, $actor, $person, $role, ModuleRoles::limits()['earliest_end'], array_key_first(RoleSuspension::REASONS), $facts);

                return true;
            } catch (ModuleRoleRefused) {
                return false;
            }
        };
        // aus einer gesperrten Zuweisung stammt keine Rolle; dass es sie gibt, erfährt das Modul nicht
        $functions = array_filter(array_map(fn (array $from): array => array_values(array_filter($from, fn (RoleAssignment $a): bool => $a->state === RoleAssignment::ACTIVE)), $person->fromFunctions));
        $keys = array_values(array_unique([...array_keys($functions), ...array_keys($person->running), ...array_keys($person->requests), ...array_keys($person->suspensions)]));
        sort($keys);
        $roles = [];
        foreach ($keys as $role) {
            $own = $person->running[$role] ?? null;
            $suspension = $person->suspensions[$role] ?? null;
            $sources = array_map(fn (RoleAssignment $a): array => self::source('function', $a->valid_from, $a->valid_until), $functions[$role] ?? []);
            if ($own !== null) {
                $sources[] = self::source('module', $own->valid_from, $own->valid_until);
            }
            if ($sources === [] && ! isset($person->requests[$role])) {
                continue;   // ausgesetzt, aber ohne Rolle: nichts zu zeigen
            }
            $roles[] = [
                'role' => $role,
                'sources' => array_values(array_unique($sources, SORT_REGULAR)),
                'state' => match (true) {
                    $suspension !== null => 'suspended',
                    ($functions[$role] ?? []) !== [] || $own?->state === ModuleAssignment::ACTIVE => 'active',
                    $own !== null => 'resting',
                    default => 'inactive',
                },
                'pending' => match (true) {
                    isset($person->requests[$role]) => 'assign',
                    isset($person->suspensionRequests[$role]) => 'suspend',
                    default => null,
                },
                'suspension' => $suspension === null ? null
                    : ['since' => ($suspension->since ?? Carbon::now())->copy()->setTimezone(AssignmentReview::ZONE)->format('Y-m-d'), 'until' => ModuleRoles::day($suspension->until)],
                'actions' => array_values(array_filter($own === null ? [ModuleRoles::REVOKE, ModuleRoles::SUSPEND, ModuleRoles::RESUME] : ModuleRoles::ACTIONS, fn (string $action): bool => $possible($action, $role))),
            ];
        }

        return ['roles' => $roles, 'assignable' => array_values(array_filter($scope->assignable(),
            fn (string $role): bool => ! isset($person->running[$role]) && ! isset($functions[$role]) && $possible(ModuleRoles::ASSIGN, $role)))];
    }

    /** @return array{origin: string, valid_from: ?string, valid_until: ?string} */
    private static function source(string $origin, ?CarbonInterface $from, ?CarbonInterface $until): array
    {
        $time = fn (?CarbonInterface $at): ?string => $at?->toImmutable()->utc()->format('Y-m-d\TH:i:s\Z');

        return ['origin' => $origin, 'valid_from' => $time($from), 'valid_until' => $time($until)];
    }
}
