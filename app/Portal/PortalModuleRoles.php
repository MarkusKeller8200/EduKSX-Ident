<?php

namespace App\Portal;

use App\Access\AssignableRoles;
use App\Access\ModulePeople;
use App\Access\ModulePerson;
use App\Access\ModuleRoles;
use App\Access\ModuleScope;
use App\Http\Controllers\Portal\PortalController;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAssignment;
use App\Models\Organization;
use App\Models\RoleSuspension;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Im Modul vergebene und ausgesetzte Rollen für die Anzeige im Schulportal (#183, KONZEPT-ROLLEN §8m VM12, VM13). Welche
 * Knöpfe erscheinen, folgt denselben Angaben wie die Regeln; entschieden wird allein in {@see ModuleRoles}.
 */
final class PortalModuleRoles
{
    /** Höchstzahl der gezeigten Schritte je Modul; gesichtet wird nur, was auf der Seite stand. */
    public const SHOWN = 200;

    /** @var array<string, array{0: ModuleScope, 1: ModulePerson}|null> */
    private array $viewer = [];

    public function __construct(private readonly PortalContext $context, private readonly ModulePeople $people) {}

    /** Gibt es an der Schule etwas zu zeigen? Bestehendes bleibt sichtbar, auch wenn die Vergabe abgeschaltet ist. */
    public static function used(string $organizationId): bool
    {
        return AssignableRoles::enabled() || self::current(ModuleAssignment::query(), [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING], 'valid_until')->where('organization_id', $organizationId)->exists()
            || self::current(RoleSuspension::query(), [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE], 'until')->where('organization_id', $organizationId)->exists()
            || DB::table('module_role_acts')->where('organization_id', $organizationId)->whereNull('sighted_at')->exists();
    }

    /** Offene Anträge, ruhende Rollen und Module mit ungesichteten Schritten: nur die Anzahl. */
    public static function open(string $organizationId): int
    {
        return self::current(ModuleAssignment::query(), [ModuleAssignment::REQUESTED, ModuleAssignment::RESTING], 'valid_until')->where('organization_id', $organizationId)->count()
            + self::current(RoleSuspension::query(), [RoleSuspension::REQUESTED], 'until')->where('organization_id', $organizationId)->count()
            + DB::table('module_role_acts')->where('organization_id', $organizationId)->whereNull('sighted_at')->distinct()->count('module_id');
    }

    /**
     * Zuweisungen und Aussetzungen der Schule, wahlweise einer Person. Wer nur genehmigt (Schulpräsidium), sieht allein, was
     * auf einen Entscheid wartet.
     *
     * @param  callable(?string): string  $actor  Name einer handelnden Person der Schule
     * @return list<array<string, mixed>>
     */
    public function rows(callable $actor, ?string $accountId = null): array
    {
        $id = $this->context->organizationId();
        $mine = fn (Builder $q): Builder => $q->where('organization_id', $id)->when($accountId !== null, fn ($q) => $q->where('account_id', $accountId))->with(['account', 'module'])->orderBy('created_at')->orderBy('id');
        /** @var list<ModuleAssignment|RoleSuspension> $rows */
        $rows = [...$mine(self::current(ModuleAssignment::query(), [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING], 'valid_until'))->get()->all(),
            ...$mine(self::current(RoleSuspension::query(), [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE], 'until'))->get()->all()];
        if (! $this->context->can(AccessAdministration::ASSIGNMENTS_READ)) {
            $rows = array_values(array_filter($rows, fn (ModuleAssignment|RoleSuspension $r): bool => in_array($r->state, [ModuleAssignment::REQUESTED, ModuleAssignment::RESTING], true)));
        }
        $members = Membership::query()->where('organization_id', $id)->where('status', Membership::CONFIRMED)
            ->whereIn('account_id', array_map(fn (ModuleAssignment|RoleSuspension $r): string => $r->account_id, $rows))->pluck('id', 'account_id');

        return array_map(function (ModuleAssignment|RoleSuspension $row) use ($actor, $members): array {
            $suspension = $row instanceof RoleSuspension;
            $viewer = $this->viewer($row->module);
            [$steps, $hint] = $this->steps($row, $viewer);
            $by = $suspension ? $row->suspended_by : $row->granted_by;

            return ['id' => $row->id, 'kind' => $suspension ? 'aussetzung' : 'zuweisung', 'module' => PortalRoles::moduleName($row->module), 'role' => $row->role,
                'rights' => $viewer === null ? [] : $viewer[0]->labels($row->role), 'person' => PortalController::name($row->account), 'membership' => $members[$row->account_id] ?? null,
                'state' => $row->state, 'from' => PortalDates::show($suspension ? $row->since : $row->valid_from), 'until' => PortalDates::lastDay($suspension ? $row->until : $row->valid_until),
                'by' => $actor($by), 'approved_by' => $row->approved_by === null ? null : $actor($row->approved_by),
                // den Grund nur, wer entscheidet: Er steht für niemanden sonst zur Verfügung (VM10)
                'reason' => $suspension && $viewer !== null && $viewer[1]->decides($viewer[0]) && $row->account_id !== $this->context->account()->id ? (RoleSuspension::REASONS[$row->reason] ?? null) : null,
                'steps' => $steps, 'hint' => $hint];
        }, $rows);
    }

    /**
     * Schritte aus den Modulen, die noch niemand gesichtet hat (VM13), je Modul.
     *
     * @param  callable(?string): string  $actor
     * @return list<array<string, mixed>>
     */
    public function acts(callable $actor): array
    {
        $rows = DB::table('module_role_acts')->where('organization_id', $this->context->organizationId())->whereNull('sighted_at')->orderBy('created_at')->orderBy('id')->get()->groupBy('module_id');
        $me = $this->context->account()->id;
        $out = [];
        foreach (ConnectedModule::query()->whereKey($rows->keys()->all())->orderBy('module_key')->get() as $module) {
            $viewer = $this->viewer($module);
            $open = $rows[$module->id];
            $mine = $open->filter(fn (object $r): bool => in_array($me, [$r->account_id, $r->actor_id], true))->count();
            $sights = $viewer !== null && $viewer[1]->sights($viewer[0]);
            $out[] = ['module' => $module->module_key, 'name' => PortalRoles::moduleName($module), 'count' => $open->count(), 'may' => $sights && $mine < $open->count(),
                'hint' => $sights ? ($mine > 0 ? 'Schritte, die Sie selbst betreffen, sichtet eine andere Person.' : null)
                    : ($viewer === null ? 'Das Modul ist zurzeit nicht verfügbar.' : 'Sichten kann eine genehmigende Stelle, die Informationssicherheit oder der Datenschutz der Schule, sofern sie im Modul nicht selbst Rollen vergeben darf.'),
                'steps' => $open->take(self::SHOWN)->map(fn (object $r): array => ['id' => $r->id, 'at' => PortalDates::show(new \DateTimeImmutable($r->created_at, new \DateTimeZone('UTC'))), 'kind' => $r->kind, 'role' => $r->role,
                    'person' => $r->account_id === null ? 'Nach Frist gelöscht' : $actor($r->account_id), 'by' => $r->actor_id === null ? 'Nicht mehr bekannt' : $actor($r->actor_id)])->values()->all()];
        }

        return $out;
    }

    /**
     * Was in einem Modul an den Schulen dieser Person im Modul vergeben oder ausgesetzt ist (VM12): Rolle, Beginn und Ende, nie
     * ein Grund, ein Antrag oder eine handelnde Person.
     *
     * @return array<string, list<array{id: string, module: string, role: string, state: string, from: ?string, until: ?string}>> je Organisation
     */
    public static function own(Account $account): array
    {
        $out = [];
        foreach ([...self::current(ModuleAssignment::query(), ModuleAssignment::RUNNING, 'valid_until')->where('account_id', $account->id)->with('module')->orderBy('id')->get(),
            ...self::current(RoleSuspension::query(), [RoleSuspension::ACTIVE], 'until')->where('account_id', $account->id)->with('module')->orderBy('id')->get()] as $row) {
            $suspension = $row instanceof RoleSuspension;
            $out[$row->organization_id][] = ['id' => $row->id, 'module' => PortalRoles::moduleName($row->module), 'role' => $row->role, 'state' => $suspension ? 'suspended' : $row->state,
                'from' => PortalDates::show($suspension ? $row->since : $row->valid_from), 'until' => PortalDates::lastDay($suspension ? $row->until : $row->valid_until)];
        }

        return $out;
    }

    /**
     * @template T of ModuleAssignment|RoleSuspension
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $states
     * @return Builder<T>
     */
    private static function current(Builder $query, array $states, string $end): Builder
    {
        return $query->whereIn('state', $states)->where($end, '>', now());
    }

    /**
     * Angemeldete Person aus Sicht des Moduls; null, wenn das Modul an der Schule nicht verfügbar ist.
     *
     * @return array{0: ModuleScope, 1: ModulePerson}|null
     */
    private function viewer(ConnectedModule $module): ?array
    {
        if (! array_key_exists($module->id, $this->viewer)) {
            /** @var Organization $organization */
            $organization = $this->context->organization();
            $scope = $this->people->scope($module, $organization);
            $me = $this->context->account()->id;
            $this->viewer[$module->id] = $scope === null ? null : [$scope, $this->people->load($scope, [$me])[strtolower($me)]];
        }

        return $this->viewer[$module->id];
    }

    /**
     * @param  array{0: ModuleScope, 1: ModulePerson}|null  $viewer
     * @return array{0: list<string>, 1: ?string} mögliche Schritte und, warum jemand anderes entscheiden muss
     */
    private function steps(ModuleAssignment|RoleSuspension $row, ?array $viewer): array
    {
        if ($viewer === null) {
            return [[], 'Das Modul ist zurzeit nicht verfügbar.'];
        }
        [$scope, $me] = $viewer;
        if (! $me->decides($scope)) {
            return [[], null];
        }
        if ($row->account_id === $this->context->account()->id) {
            return [[], 'Das betrifft Sie selbst. Entscheiden muss eine andere Person.'];
        }
        $end = $row->state === ModuleAssignment::REQUESTED ? 'reject' : 'withdraw';
        if (! in_array($row->state, [ModuleAssignment::REQUESTED, ModuleAssignment::RESTING], true)) {
            return [[$end], null];
        }
        $by = $row instanceof RoleSuspension ? $row->suspended_by : $row->granted_by;
        $hint = match (true) {
            $me->granting($scope) !== null => 'Sie dürfen in diesem Modul selbst Rollen vergeben. Bestätigen muss eine andere Person.',
            ! $me->decides($scope, ModuleRoles::WAITING_DAYS) => 'Bestätigen kann nur, wer seine genehmigende Rolle seit mindestens '.ModuleRoles::WAITING_DAYS.' Tagen hat.',
            $by === null && $row->state === ModuleAssignment::REQUESTED => 'Das antragstellende Konto gibt es nicht mehr. Der Antrag muss neu gestellt werden.',
            $by !== null && ($by === $this->context->account()->id || isset($me->traces[ModulePeople::grantedBy($scope->organization->id, $by)])) => 'Bestätigen muss eine Person, die von der antragstellenden Person unabhängig ist.',
            default => null,
        };

        return [$hint === null ? ['approve', $end] : [$end], $hint];
    }
}
