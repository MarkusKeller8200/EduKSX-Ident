<?php

namespace App\Access;

use App\Instances\AccountForms;
use App\Models\AccessProposal;
use App\Models\AccessProposalTransfer;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Portal\PortalDates;
use App\Portal\PortalRoles;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lokal geführte Rollen eines Moduls als Vorschläge (#159; Architektur KONZEPT-ROLLEN §8n UE1 bis UE13, KONZEPT-IDENT IA12).
 *
 * 1. {@see receive()}: Das Modul übergibt mit seinem Dienst-Token. Ident hält die Übergabe höchstens 10 Minuten vor.
 * 2. {@see accept()}: Die Rechteverwaltung der Schule bestätigt sie mit frischem Passkey; erst dann gibt es Vorschläge.
 * 3. {@see choices()}: Was aus einem Vorschlag höchstens werden darf. Geprüft wird gegen den Stand, der dann gilt, und auf
 *    der Ebene der Rechte: nie mehr als bisher im Modul, nie Neues in einem anderen Modul (UE5).
 *
 * Alle Angaben des Moduls sind ungeprüft. Ein Vorschlag gibt nie ein Recht; nach dem Entscheid bleibt nur ein Merker.
 *
 * @phpstan-type Entry array{sub: string, role: string, scopes: array<string, string>, valid_until?: string}
 * @phpstan-type Row array{name: ?string, role: string, until: ?string, cause: ?string, account: ?string}
 */
final class AccessProposals
{
    /** So lange wartet eine Übergabe auf die Bestätigung (IA12). */
    public const MINUTES = 10;

    /** Offene Vorschläge verfallen nach so vielen Tagen; der Merker bleibt so viele Monate (UE7; Dauer ZU PRÜFEN). */
    public const DAYS = 30;

    public const MARKER_MONTHS = 12;

    /** So oft darf ein Vorschlag verfallen: Danach lässt er sich nicht mehr übergeben (UE7). */
    private const LAPSES = 2;

    /** Auch eine Rolle ohne Recht öffnet ein Modul: Das zählt als etwas Neues. */
    private const ENTRY = '@zugang';

    /** Recht, im Modul selbst Rollen zu vergeben (#183, VM4): steht in keinem Manifest. */
    private const GRANTS = '@vergabe';

    public function __construct(private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments,
        private readonly ModulePeople $people, private readonly ModuleRoles $moduleRoles, private readonly PortalRoles $roles) {}

    /**
     * Eingeschaltet in der Installation und für dieses Modul an dieser Schule (UE13), und die Schule kann im Portal bestätigen (UE11)?
     * Nie für ein Modul ohne Schule beim Konto: Die Übergabe nennt je Konto die Schule (UE5, #246).
     */
    public static function open(ConnectedModule $module, Organization $organization): bool
    {
        return (bool) config('ident.access_proposals.enabled', false) && $organization->portal_enabled_at !== null && AccountForms::knowsSchool($module)
            && DB::table('access_proposal_openings')->where('organization_id', $organization->id)->where('module_id', $module->id)->exists();
    }

    /**
     * Übergabe vorhalten. Je Instanz und Schule gibt es höchstens eine: Eine neue ersetzt die bisherige.
     *
     * @param  list<Entry>  $entries  geprüft nach `spec/v2/access-proposals-request`
     * @return array{outcome: 'accepted'|'unchanged'|'conflict', transfer: ?AccessProposalTransfer}
     */
    public function receive(ModuleInstance $instance, Organization $organization, string $nonce, array $entries): array
    {
        return DB::transaction(function () use ($instance, $organization, $nonce, $entries): array {
            ModuleInstance::query()->whereKey($instance->id)->lockForUpdate()->first();   // zwei gleichzeitige Übergaben derselben Instanz
            $current = AccessProposalTransfer::query()->where('instance_id', $instance->id)->where('organization_id', $organization->id)->lockForUpdate()->first();
            if ($current !== null && $current->expires_at > Carbon::now() && hash_equals($current->nonce, $nonce)) {
                return self::sorted($current->entries) === self::sorted($entries) ? ['outcome' => 'unchanged', 'transfer' => $current] : ['outcome' => 'conflict', 'transfer' => null];
            }
            $current?->delete();

            return ['outcome' => 'accepted', 'transfer' => AccessProposalTransfer::query()->create(['organization_id' => $organization->id, 'instance_id' => $instance->id,
                'nonce' => $nonce, 'entries' => $entries, 'expires_at' => Carbon::now()->addMinutes(self::MINUTES)->startOfSecond()])];
        }, 3);
    }

    /** Übergabe, die noch wartet; Instanz und Modul sind aktiv, der Schule zugeordnet und eingeschaltet. */
    public function find(string $id): ?AccessProposalTransfer
    {
        $transfer = AccessProposalTransfer::query()->whereKey($id)->where('expires_at', '>', Carbon::now())
            ->whereHas('instance', fn (Builder $q) => $q->whereHas('serviceAccount', fn (Builder $s) => $s->where('status', 'active'))->whereHas('module', fn (Builder $m) => $m->where('active', true)))
            ->with(['organization', 'instance.module'])->first();

        return $transfer !== null && in_array(strtolower($transfer->organization_id), array_map(strtolower(...), $transfer->instance->organizationIds()), true)
            && self::open($transfer->instance->module, $transfer->organization) ? $transfer : null;
    }

    /**
     * Was aus jedem Eintrag wird. `cause` leer heisst: Es entsteht ein Vorschlag. Namen nur von Personen dieser Schule.
     *
     * @return list<Row>
     */
    public function rows(AccessProposalTransfer $transfer): array
    {
        $organization = $transfer->organization;
        $module = $transfer->instance->module;
        $accounts = Account::query()->where('issuer', (string) config('ident.issuer'))->whereIn('subject', array_column($transfer->entries, 'sub'))->get()->keyBy('subject');
        $members = Membership::query()->where('organization_id', $organization->id)->where('status', Membership::CONFIRMED)->whereIn('account_id', $accounts->modelKeys())->pluck('account_id')->flip();
        $excluded = $this->assignments->pupilsOrGuardians((string) $organization->id, array_values(array_map(strval(...), $accounts->modelKeys())));
        $known = AccessProposal::query()->where('organization_id', $organization->id)->where('module_id', $module->id)->whereIn('account_id', $accounts->modelKeys())->get()
            ->keyBy(fn (AccessProposal $p): string => "{$p->account_id}|{$p->role}");
        $roles = (array) ($this->people->scope($module, $organization)->manifest['roles'] ?? []);
        $today = Carbon::now(PortalDates::ZONE)->toDateString();
        $rows = [];
        foreach ($transfer->entries as $entry) {
            $account = $accounts[$entry['sub']] ?? null;
            $member = $account !== null && $members->has($account->id);
            $before = $account === null ? null : $known["{$account->id}|{$entry['role']}"] ?? null;
            $cause = match (true) {
                ! $member => 'not_member',
                isset($excluded[$account->id]) => 'not_eligible',
                ! array_key_exists($entry['role'], $roles) => 'unknown_role',
                $entry['scopes'] !== ['organization' => strtolower((string) $organization->id)] => 'unknown_scope',   // Ident führt keine Klassen und Standorte (UE4, UE12)
                isset($entry['valid_until']) && $entry['valid_until'] < $today => 'expired',
                $before === null => null,
                default => match ($before->state) {
                    AccessProposal::OPEN => $before->expires_at > Carbon::now() ? 'already_open' : ($before->lapses + 1 < self::LAPSES ? null : 'lapsed'),
                    AccessProposal::LAPSED => $before->lapses < self::LAPSES ? null : 'lapsed',
                    default => $before->outcome(),
                },
            };
            $rows[] = ['name' => $member ? trim((string) $account->display_name) : null, 'role' => $entry['role'], 'until' => $entry['valid_until'] ?? null,
                'cause' => $cause, 'account' => $member ? (string) $account->id : null];
        }

        return $rows;
    }

    /**
     * Aus der bestätigten Übergabe Vorschläge anlegen; die Übergabe ist danach weg.
     *
     * @return array{created: int, refused: array<string, int>}
     */
    public function accept(AccessProposalTransfer $transfer): array
    {
        return DB::transaction(function () use ($transfer): array {
            if (AccessProposalTransfer::query()->whereKey($transfer->id)->where('expires_at', '>', Carbon::now())->lockForUpdate()->first() === null) {
                throw new ProblemException(409, 'transfer_closed', 'Diese Übergabe gilt nicht mehr. Bitte im Modul neu beginnen.');
            }
            // gegen einen gleichzeitigen Austritt: Er wartet, oder die Zugehörigkeit gilt hier schon nicht mehr
            Membership::query()->where('organization_id', $transfer->organization_id)->whereIn('account_id', Account::query()->where('issuer', (string) config('ident.issuer'))
                ->whereIn('subject', array_column($transfer->entries, 'sub'))->select('id'))->orderBy('id')->lockForUpdate()->get(['id']);
            $this->lapse($transfer->organization_id);
            $created = 0;
            $refused = [];
            foreach ($this->rows($transfer) as $row) {
                if ($row['cause'] !== null || $row['account'] === null) {
                    $refused[(string) $row['cause']] = ($refused[(string) $row['cause']] ?? 0) + 1;

                    continue;
                }
                AccessProposal::query()->updateOrCreate(['organization_id' => $transfer->organization_id, 'module_id' => $transfer->instance->module_id, 'account_id' => $row['account'], 'role' => $row['role']],
                    ['state' => AccessProposal::OPEN, 'valid_until' => $row['until'], 'assignment_id' => null, 'expires_at' => Carbon::now()->addDays(self::DAYS)]);
                $created++;
            }
            AccessProposalTransfer::query()->whereKey($transfer->id)->delete();

            return ['created' => $created, 'refused' => $refused];
        }, 3);
    }

    public function cancel(AccessProposalTransfer $transfer): void
    {
        AccessProposalTransfer::query()->whereKey($transfer->id)->delete();
    }

    /**
     * Was aus dem Vorschlag werden darf (UE5): Funktionsrollen, die im Modul höchstens dieselben Rechte und anderswo nichts Neues
     * geben; sonst höchstens die Rolle allein in diesem Modul (§8m VM2). `more` nennt, was eine Funktionsrolle zusätzlich gäbe.
     *
     * @return array{roles: list<array{key: string, label: string, second_person: bool, basis: bool}>, alone: bool, more: list<array{label: string, rights: list<string>}>}
     */
    public function choices(AccessProposal $proposal, string $actorId): array
    {
        $none = ['roles' => [], 'alone' => false, 'more' => []];
        $scope = self::open($proposal->module, $proposal->organization) ? $this->people->scope($proposal->module, $proposal->organization) : null;
        if ($scope === null) {
            return $none;
        }
        $person = $this->people->load($scope, [$proposal->account_id])[strtolower($proposal->account_id)];
        if (! $person->member || $person->locked || $person->excluded || strtolower($actorId) === strtolower($proposal->account_id)) {
            return $none;
        }
        $organizationId = (string) $proposal->organization_id;
        $all = $this->access->all($organizationId);
        $granters = $this->access->granters($organizationId);
        $had = [];
        foreach ($this->standing($proposal) as $role) {
            foreach (self::rights($all, $role, $granters) as $module => $rights) {
                $had[$module] = [...$had[$module] ?? [], ...$rights];
            }
        }
        $own = $proposal->module->module_key;
        $had[$own] = [...$had[$own] ?? [], ...self::labels($all[$own] ?? [], [$proposal->role]), self::ENTRY => true];
        $names = $this->roles->modules();
        $out = $none;
        foreach ((array) ($all[$own]['function_roles'] ?? []) as $role => $given) {
            $role = (string) $role;
            if (! in_array($proposal->role, (array) $given, true) || ! $this->roles->offered($role, $organizationId)) {
                continue;
            }
            $label = $this->roles->label($role, $organizationId);
            $more = [];
            foreach (self::rights($all, $role, $granters) as $module => $rights) {
                foreach (array_diff_key($rights, $had[$module] ?? []) as $right) {
                    $more[] = ($names[$module] ?? $module).": {$right}";
                }
            }
            $base = CustomRole::base($role, $this->access->roles($organizationId)) ?? $role;
            if (AccessAdministration::rights($base) !== []) {
                $more[] = 'Ident: Rechteverwaltung oder Aufsicht der Schule';
            }
            if ($more === []) {
                $out['roles'][] = ['key' => $role, 'label' => $label, 'second_person' => $this->assignments->needsSecondPerson($role, $organizationId),
                    'basis' => RoleCatalog::basisRequired($role)];
            } else {
                $out['more'][] = ['label' => $label, 'rights' => $more];
            }
        }
        $out['alone'] = $out['roles'] === [] && $this->moduleRoles->mayTakeOver($scope, $actorId, $person, $proposal->role);

        return $out;
    }

    /** Entschieden: Vom Vorschlag bleibt nur der Merker (UE7), dazu die Zuweisung daraus. */
    public function close(AccessProposal $proposal, string $state, ?string $assignmentId = null): void
    {
        $proposal->forceFill(['state' => $state, 'valid_until' => null, 'assignment_id' => $assignmentId, 'expires_at' => Carbon::now()->addMonths(self::MARKER_MONTHS)])->save();
    }

    /** Verfallenes löschen: Übergaben nach 10 Minuten, Vorschläge nach 30 Tagen, Merker nach 12 Monaten. */
    public function prune(): int
    {
        return (int) AccessProposalTransfer::query()->where('expires_at', '<=', Carbon::now())->delete() + $this->lapse()
            + (int) AccessProposal::query()->where('state', '!=', AccessProposal::OPEN)->where('expires_at', '<=', Carbon::now())->delete();
    }

    /** Token widerrufen oder Instanz gesperrt: Was damit übergeben wurde, gilt nicht mehr (wie IA13). */
    public static function dropInstance(string $instanceId): void
    {
        AccessProposalTransfer::query()->where('instance_id', $instanceId)->delete();
    }

    /** Zugehörigkeit zu Ende: Offene Vorschläge gibt es dann nicht mehr. */
    public static function endMembership(string $accountId, string $organizationId): void
    {
        AccessProposal::query()->where('account_id', $accountId)->where('organization_id', $organizationId)->where('state', AccessProposal::OPEN)->delete();
    }

    /** Ausschalten für ein Modul an einer Schule: Was offen ist, fällt weg. */
    public static function shut(string $organizationId, string $moduleId): void
    {
        DB::transaction(function () use ($organizationId, $moduleId): void {
            DB::table('access_proposal_openings')->where('organization_id', $organizationId)->where('module_id', $moduleId)->delete();
            AccessProposal::query()->where('organization_id', $organizationId)->where('module_id', $moduleId)->where('state', AccessProposal::OPEN)->delete();
            AccessProposalTransfer::query()->where('organization_id', $organizationId)->whereHas('instance', fn (Builder $q) => $q->where('module_id', $moduleId))->delete();
        });
    }

    /**
     * Für den Vergleich zweier Übergaben: gleiche Angaben in anderer Reihenfolge der Felder sind gleich, «0123» und «123» nicht.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }

    private function lapse(?string $organizationId = null): int
    {
        return DB::transaction(function () use ($organizationId): int {
            $due = AccessProposal::query()->where('state', AccessProposal::OPEN)->where('expires_at', '<=', Carbon::now())
                ->when($organizationId !== null, fn (Builder $q) => $q->where('organization_id', $organizationId))->orderBy('id')->lockForUpdate()->with('module')->get();
            foreach ($due as $proposal) {
                $proposal->forceFill(['lapses' => $proposal->lapses + 1]);
                $this->close($proposal, AccessProposal::LAPSED);
            }
            foreach ($due->groupBy(fn (AccessProposal $p): string => "{$p->organization_id}|{$p->module->module_key}") as $key => $group) {
                [$organization, $module] = explode('|', (string) $key);
                SecurityLog::step('ident.proposal.lapsed', null, 'ok', $organization, ['module' => $module, 'count' => count($group)], null, Actor::system());
            }

            return count($due);
        }, 3);
    }

    /**
     * Funktionsrollen, die die Person schon für die ganze Schule hat, und zwar mindestens so lange, wie der Vorschlag reicht.
     *
     * @return list<string>
     */
    private function standing(AccessProposal $proposal): array
    {
        $until = PortalDates::until($proposal->valid_until);

        return array_values(array_map(fn (RoleAssignment $a): string => $a->function_role, array_filter($this->assignments->effective($proposal->account, (string) $proposal->organization_id),
            fn (RoleAssignment $a): bool => array_keys($a->scopes) === ['organization'] && ($a->valid_until === null || ($until !== null && $a->valid_until >= $until)))));
    }

    /**
     * Rechte einer Funktionsrolle je Modul, samt geerbten. Die Zugangsrolle und das Recht, im Modul zu vergeben, erbt niemand.
     *
     * @param  array<string, array<string, mixed>>  $all
     * @param  array<string, list<string>>  $granters
     * @return array<string, array<string, string>> Modul → Recht → Bezeichnung
     */
    private static function rights(array $all, string $role, array $granters): array
    {
        $out = [];
        foreach ($all as $module => $access) {
            $given = [];
            foreach (CustomRole::sources($role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
                $mapped = (array) ($access['function_roles'][$source] ?? []);
                $given = [...$given, ...($source === $role ? $mapped : array_diff($mapped, (array) ($access[AccessRole::KEY] ?? [])))];
            }
            $rights = self::labels($access, array_values(array_map(strval(...), $given)));
            if ($given !== []) {
                $out[$module] = [self::ENTRY => 'Zugang zum Modul', ...$rights];
            }
            if (in_array($role, $granters[$module] ?? [], true)) {
                $out[$module][self::GRANTS] = 'Rollen im Modul vergeben';
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $access
     * @param  list<string>  $roles
     * @return array<string, string> Recht → Bezeichnung
     */
    private static function labels(array $access, array $roles): array
    {
        $out = [];
        foreach ($roles as $role) {
            foreach ((array) ($access['roles'][$role] ?? []) as $right) {
                $label = $access['abilities'][$right]['label'] ?? null;
                $out[(string) $right] = is_string($label) ? $label : (string) $right;
            }
        }

        return $out;
    }
}
