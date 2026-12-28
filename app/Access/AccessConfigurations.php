<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Instances\AccountForms;
use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use App\Models\Organization;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Access\RoleMapping;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Zuordnung Funktionsrolle → Modulrollen je Schule und Modul entwerfen, prüfen, freigeben und veröffentlichen (#36 T6;
 * Rollenkonzept «Veröffentlichung von Berechtigungskonfigurationen», R15, R31, R39, R40). Die Regeln kommen aus dem
 * Core ({@see RoleMapping}, {@see ManifestRelease}); hier stehen Speicherung, zweite Person und Veröffentlichung.
 *
 * - Nur die veröffentlichte Version gilt, je Organisation und Modul höchstens eine; die bisherige wird im selben Schritt
 *   abgelöst. Offene Entwürfe auf der alten Basis enden damit.
 * - Die Freigabe gilt für genau diesen Inhalt, diese Basis und dieses Manifest ({@see binding()}). Hat sich etwas
 *   geändert, wird neu validiert.
 * - Eine zweite Person genehmigt, wenn eine Rolle ein geschütztes Recht gewinnt, eine wartende Änderung der Vorlage
 *   übernommen wird (E74) oder die beantragende Person selbst eine Rolle hat, die Rechte gewinnt. Wer eine solche Rolle
 *   hat, genehmigt nicht.
 * - Sperren und Entzüge stehen im Sperrstand und bleiben von jeder Veröffentlichung unberührt (R39).
 *
 * Wie bei den Zuweisungen handelt der Plattformbetrieb nur auf schriftlichen Auftrag der Schule (E55, HI12); ob die
 * genannten Konten befugt sind, belegt der Auftrag.
 */
final class AccessConfigurations
{
    /** Offene Entwürfe ohne Entscheid enden nach so vielen Tagen. */
    public const OPEN_DAYS = 90;

    public function __construct(private readonly AccessRegister $register, private readonly OrganizationAccess $access,
        private readonly AccessChanges $changes, private readonly Staffing $staffing, private readonly AccessNotices $notices) {}

    /**
     * Entwurf auf der Basis der veröffentlichten Version.
     *
     * @param  array<string, list<string>|null>  $changes  Funktionsrolle → Modulrollen; [] = keine, null = zurück zur Vorlage
     * @param  array{for: list<string>, task: string, confirmed: bool}|null  $access  Freigabe der Zugangsrolle (#161, GR3): Funktionsrollen,
     *                                                                                Aufgabe der Schule, Bestätigung; null = wie bisher, leere Liste = keine
     * @param  array{roles: list<string>, granters: list<string>, task: string, confirmed: bool}|null  $assignable  Freigabe der Vergabe im Modul (#183, VM3,
     *                                                                                                              VM4): Rollen und vergebende Funktionsrollen; null = wie bisher, leer = keine
     * @param  bool  $acceptUpdate  wartende Änderungen der Vorlage und der Elternrollen übernehmen (E74)
     */
    public function draft(Organization $organization, ConnectedModule $module, array $changes, bool $acceptUpdate, Account $requestedBy, string $order, string $operator, ?array $access = null, ?array $assignable = null): AccessConfiguration
    {
        $this->assertMember($organization->id, $requestedBy, 'Das beantragende Konto');

        return DB::transaction(function () use ($organization, $module, $changes, $acceptUpdate, $requestedBy, $order, $operator, $access, $assignable) {
            $manifest = $this->manifest($module);
            $rows = $this->hold($organization->id, $module);
            $published = $rows->firstWhere('state', AccessConfiguration::PUBLISHED);
            $content = $published->content ?? [];
            foreach ($changes as $role => $moduleRoles) {
                if ($moduleRoles === null) {
                    unset($content[$role]);
                } else {
                    $content[$role] = $moduleRoles;
                }
            }
            ksort($content);
            $this->assertValid($manifest->access, $organization->id, $content);
            $release = $access === null ? $published?->access_release : $this->release($manifest->access, $organization->id, $published, $access, $order);
            $assignableRelease = $assignable === null ? $published?->assignable_release : $this->assignableRelease($module, $manifest->access, $organization->id, $published, $assignable, $order);

            return AccessConfiguration::query()->create([
                'organization_id' => $organization->id, 'module_id' => $module->id,
                'version' => ((int) $rows->max('version')) + 1, 'base_version' => $published->version ?? 0,
                'state' => AccessConfiguration::DRAFT, 'content' => $content, 'access_release' => $release, 'assignable_release' => $assignableRelease,
                'released' => $published === null || $acceptUpdate ? AccessRole::snapshot($manifest->access) : $published->released,
                'accepts_update' => $acceptUpdate, 'needs_approval' => true, 'requested_by' => $requestedBy->id,
                'order_reference' => $order, 'operator' => $operator,
            ]);
        });
    }

    /**
     * Entwurf prüfen und die Wirkung berechnen (R31): Welche Rolle gewinnt oder verliert welche Rechte, und braucht es
     * eine zweite Person?
     *
     * @return array{roles: array<string, array{gained: list<string>, lost: list<string>}>, updates: array<string, list<string>>, access: array{gained: list<string>, lost: list<string>}, assignable: array{gained: list<string>, lost: list<string>, granters_gained: list<string>, granters_lost: list<string>}, approval: bool}
     */
    public function validate(AccessConfiguration $configuration, string $order, string $operator): array
    {
        return $this->step($configuration, AccessConfiguration::OPEN, $order, $operator, function (AccessConfiguration $c, ModuleAccessManifest $manifest): array {
            $this->assertBase($c);
            $this->assertValid($manifest->access, $c->organization_id, $c->content);
            $impact = $this->impact($c, $manifest);
            $c->forceFill(['state' => AccessConfiguration::VALIDATED, 'needs_approval' => $impact['approval'],
                'binding' => $this->binding($c, $manifest), 'approved_by' => null, 'approved_at' => null])->save();

            return $impact;
        });
    }

    /**
     * Wirkung ansehen, ohne den Stand zu ändern (#187); wirft wie {@see validate()}, wenn der Entwurf veraltet oder unzulässig ist.
     *
     * @return array{roles: array<string, array{gained: list<string>, lost: list<string>}>, updates: array<string, list<string>>, access: array{gained: list<string>, lost: list<string>}, assignable: array{gained: list<string>, lost: list<string>, granters_gained: list<string>, granters_lost: list<string>}, approval: bool}
     */
    public function preview(AccessConfiguration $configuration): array
    {
        $manifest = $this->manifest($configuration->module ?? $this->refuse('Dieses Modul gibt es nicht mehr.'));
        $this->assertBase($configuration);
        $this->assertValid($manifest->access, $configuration->organization_id, $configuration->content);

        return $this->impact($configuration, $manifest);
    }

    public function submit(AccessConfiguration $configuration, string $order, string $operator): void
    {
        $this->step($configuration, [AccessConfiguration::VALIDATED], $order, $operator,
            fn (AccessConfiguration $c) => $c->forceFill(['state' => AccessConfiguration::SUBMITTED])->save());
    }

    /** Genehmigung durch eine unabhängige zweite Person (R15, R32). */
    public function approve(AccessConfiguration $configuration, Account $approver, string $order, string $operator): void
    {
        $this->step($configuration, [AccessConfiguration::SUBMITTED], $order, $operator, function (AccessConfiguration $c, ModuleAccessManifest $manifest) use ($approver): void {
            $this->assertMember($c->organization_id, $approver, 'Das genehmigende Konto');
            if ($c->requested_by === null) {
                $this->refuse('Das beantragende Konto gibt es nicht mehr; der Entwurf muss neu gestellt werden (F57).');
            }
            if ($c->requested_by === $approver->id) {
                $this->refuse('Den eigenen Entwurf genehmigt niemand selbst (R15, R32).');
            }
            $this->assertBound($c, $manifest);
            if ($this->holdsGaining($c->organization_id, $approver->id, $this->impact($c, $manifest)['roles'])) {
                $this->refuse('Wer selbst eine Rolle hat, die mit dieser Änderung Rechte gewinnt, genehmigt sie nicht (R15, R32).');
            }
            $this->assertNoGranter($c, $approver);
            $c->forceFill(['state' => AccessConfiguration::APPROVED, 'approved_by' => $approver->id, 'approved_at' => Carbon::now()])->save();
        });
    }

    public function reject(AccessConfiguration $configuration, string $order, string $operator): void
    {
        $this->step($configuration, AccessConfiguration::OPEN, $order, $operator,
            fn (AccessConfiguration $c) => $c->forceFill(['state' => AccessConfiguration::REJECTED, 'ended_at' => Carbon::now()])->save());
    }

    /** Veröffentlichen: löst die bisherige Version ab, gilt sofort und geht an das Modul (R39). */
    public function publish(AccessConfiguration $configuration, string $order, string $operator): void
    {
        $this->step($configuration, [AccessConfiguration::VALIDATED, AccessConfiguration::APPROVED], $order, $operator, function (AccessConfiguration $c, ModuleAccessManifest $manifest): void {
            // beim Veröffentlichen neu rechnen: seit der Validierung kann die beantragende Person eine Rolle erhalten haben
            if ($c->state === AccessConfiguration::VALIDATED && ($c->needs_approval || $this->impact($c, $manifest)['approval'])) {
                $this->refuse('Diese Änderung braucht die Freigabe einer zweiten Person (R15).');
            }
            $this->assertBase($c);
            $this->assertBound($c, $manifest);
            if ($c->state === AccessConfiguration::APPROVED) {
                // die genehmigende Person muss auch jetzt noch unabhängig sein (R15, R32)
                $approver = $c->approved_by === null ? null : Account::query()->find($c->approved_by);
                if ($approver === null || $this->holdsGaining($c->organization_id, $approver->id, $this->impact($c, $manifest)['roles'])) {
                    $this->refuse('Die genehmigende Person ist nicht mehr unabhängig oder gelöscht. Bitte neu validieren und freigeben (R15, R40).');
                }
                $this->assertMember($c->organization_id, $approver, 'Das genehmigende Konto');
                $this->assertNoGranter($c, $approver);
            }
            $before = $this->access->for($c->module, $c->organization_id) ?? [];
            $oldVersion = $this->access->version($c->module, $c->organization_id);
            $now = Carbon::now();
            foreach ($this->hold($c->organization_id, $c->module) as $row) {
                if ($row->id === $c->id) {
                    continue;
                }
                if ($row->state === AccessConfiguration::PUBLISHED) {
                    $row->forceFill(['state' => AccessConfiguration::SUPERSEDED, 'ended_at' => $now])->save();
                } elseif (in_array($row->state, AccessConfiguration::OPEN, true)) {
                    $row->forceFill(['state' => AccessConfiguration::REJECTED, 'ended_at' => $now])->save();   // alte Basis (R40)
                    OperatorLog::record($c->operator, 'access_config.outdated', $c->organization_id, ['configuration_id' => $row->id, 'version' => $row->version]);
                }
            }
            $c->forceFill(['state' => AccessConfiguration::PUBLISHED, 'published_at' => $now])->save();
            $this->announce($c->module, $c->organization_id, $before, $oldVersion);
        });
    }

    /**
     * Neue Fassung des Manifests freigegeben ({@see AccessRegister::approve()}): Je Organisation wird der bisherige Stand
     * festgehalten, damit Erweiterungen der Vorlage auf die Schule warten (E74, R29), und die neue Version gemeldet.
     * Innerhalb der Transaktion der Freigabe.
     *
     * @param  callable(): mixed  $activate  schaltet die Fassung wirksam
     */
    public function switchManifest(ConnectedModule $module, ?ModuleAccessManifest $previous, callable $activate): void
    {
        $connected = $this->organizations($module);
        // auch Organisationen ohne Instanz, aber mit Zuweisungen: ein Entzug zählt für die Besetzung (C3)
        $assigned = RoleAssignment::query()->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->distinct()->pluck('organization_id')
            ->map(fn ($id) => strtolower((string) $id))->all();
        $organizations = array_unique([...$connected, ...$assigned]);
        sort($organizations);
        $before = [];
        foreach ($organizations as $organizationId) {
            if ($previous !== null && in_array($organizationId, $connected, true)) {
                $this->baseline($module, $organizationId, $previous->access);
            }
            $before[$organizationId] = [$this->access->for($module, $organizationId) ?? [], $this->access->version($module, $organizationId)];
        }
        $activate();
        $this->withdrawAccess($module);
        $this->withdrawAssignable($module);
        foreach ($before as $organizationId => [$access, $version]) {
            if ($version !== null) {
                $this->announce($module, $organizationId, $access, $version);
            }
        }
    }

    /**
     * Was das Modul nicht mehr vorschlägt, aus den Freigaben der Zugangsrolle streichen: Schlägt es das später wieder vor,
     * braucht es eine neue Freigabe der Schule (#161, GR3). Offene Entwürfe ebenso.
     */
    private function withdrawAccess(ConnectedModule $module): void
    {
        $manifest = $this->register->current($module)->access ?? [];
        $rows = AccessConfiguration::query()->where('module_id', $module->id)->whereNotNull('access_release')
            ->whereIn('state', [AccessConfiguration::PUBLISHED, ...AccessConfiguration::OPEN])->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $release = $row->access_release;
            $kept = AccessRole::released($manifest, $row, $this->access->roles($row->organization_id));
            $gone = array_values(array_diff($release['for'] ?? [], $kept));
            if ($release === null || $gone === []) {
                continue;
            }
            $row->forceFill(['access_release' => $kept === [] ? null : [...$release, 'for' => $kept]])->save();
            OperatorLog::record('planer', 'access_config.access_withdrawn', $row->organization_id, ['configuration_id' => $row->id, 'version' => $row->version, 'roles' => $gone]);
        }
    }

    /**
     * Rollen, die das Modul nicht mehr als vergebbar kennzeichnet, aus den Freigaben streichen: Kennzeichnet es sie später
     * wieder, braucht es eine neue Freigabe der Schule (#183, VM18). Offene Entwürfe ebenso.
     */
    private function withdrawAssignable(ConnectedModule $module): void
    {
        $marked = AssignableRoles::marked($this->register->current($module)->access ?? []) ?? [];
        $rows = AccessConfiguration::query()->where('module_id', $module->id)->whereNotNull('assignable_release')
            ->whereIn('state', [AccessConfiguration::PUBLISHED, ...AccessConfiguration::OPEN])->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $release = $row->assignable_release;
            $gone = array_values(array_diff($release['roles'] ?? [], $marked));
            if ($release === null || $gone === []) {
                continue;
            }
            $kept = array_values(array_intersect($release['roles'], $marked));
            $row->forceFill(['assignable_release' => $kept === [] ? null : [...$release, 'roles' => $kept]])->save();
            OperatorLog::record('planer', 'access_config.assignable_withdrawn', $row->organization_id, ['configuration_id' => $row->id, 'version' => $row->version, 'roles' => $gone]);
        }
    }

    /** Ausgangsstand für alle Organisationen mit diesem Modul festhalten, die noch keinen haben (täglich). */
    public function baselines(): int
    {
        $created = 0;
        foreach (ConnectedModule::query()->active()->orderBy('module_key')->get() as $module) {
            foreach ($this->organizations($module) as $organizationId) {
                $created += DB::transaction(function () use ($module, $organizationId): int {
                    ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->lockForUpdate()->get();
                    $current = $this->register->current($module);

                    return $current !== null && $this->baseline($module, $organizationId, $current->access) ? 1 : 0;
                });
            }
        }

        return $created;
    }

    /** Offene Entwürfe nach {@see OPEN_DAYS} Tagen beenden, abgelöste und abgelehnte Versionen nach der Frist löschen (F38). */
    public function purge(): int
    {
        $now = Carbon::now();
        $expired = AccessConfiguration::query()->whereIn('state', AccessConfiguration::OPEN)->where('updated_at', '<', $now->copy()->subDays(self::OPEN_DAYS))
            ->incrementEach(['lock_version' => 1], ['state' => AccessConfiguration::REJECTED, 'ended_at' => $now, 'operator' => 'planer', 'updated_at' => $now]);
        $deleted = AccessConfiguration::query()->whereIn('state', [AccessConfiguration::REJECTED, AccessConfiguration::SUPERSEDED])
            ->where('ended_at', '<', $now->copy()->subYears(max(1, (int) config('ident.assignments.retention_years', 5))))->delete();
        if ($expired + $deleted > 0) {
            OperatorLog::record('planer', 'access_config.purged', null, ['expired' => $expired, 'deleted' => $deleted]);
        }

        return $deleted;
    }

    /**
     * Wartende Änderungen eines Updates für die Organisation (E74), leer ohne.
     *
     * @return array<string, list<string>>
     */
    public function waiting(ConnectedModule $module, string $organizationId): array
    {
        $published = $this->access->published($module, $organizationId);
        $current = $this->register->current($module);

        return $published === null || $current === null ? [] : AccessRole::withoutProposal(ManifestRelease::pending($current->access, $published->released), $current->access);
    }

    /** @param  array<string, mixed>  $manifest */
    private function baseline(ConnectedModule $module, string $organizationId, array $manifest): bool
    {
        $rows = $this->hold($organizationId, $module);
        if ($rows->contains('state', AccessConfiguration::PUBLISHED)) {
            return false;
        }
        $now = Carbon::now();
        AccessConfiguration::query()->create([
            'organization_id' => $organizationId, 'module_id' => $module->id, 'version' => ((int) $rows->max('version')) + 1,
            'base_version' => 0, 'state' => AccessConfiguration::PUBLISHED, 'content' => [], 'released' => AccessRole::snapshot($manifest),
            'accepts_update' => false, 'needs_approval' => false, 'published_at' => $now, 'order_reference' => 'baseline', 'operator' => 'planer',
        ]);
        OperatorLog::record('planer', 'access_config.baseline', $organizationId, ['module' => $module->module_key]);

        return true;
    }

    /**
     * Wirkung einer geänderten Konfiguration festhalten und melden: Entzüge der eingeschränkten Bearbeitung (EA7),
     * Meldeaufträge für Zuweisungen, die Halt- oder Einschränkungsrecht gewinnen oder verlieren (HI12), neue Version.
     *
     * @param  array<string, mixed>  $before
     */
    private function announce(ConnectedModule $module, string $organizationId, array $before, ?string $oldVersion): void
    {
        $after = $this->access->for($module, $organizationId) ?? [];
        $this->staffing->recordConfigurationChange($organizationId, $module->module_key, $before, $after);
        foreach (RoleAssignment::query()->where('organization_id', $organizationId)->where('state', RoleAssignment::ACTIVE)->orderBy('id')->get() as $assignment) {
            $had = AccessRegister::grantsSpecial($before, $assignment->function_role);
            $has = AccessRegister::grantsSpecial($after, $assignment->function_role);
            if ($had !== $has) {
                $this->notices->forAssignment($assignment, $has ? 'granted' : 'withdrawn');
            }
        }
        $version = $this->access->version($module, $organizationId);
        if ($version !== null && $version !== $oldVersion) {
            $this->changes->record($organizationId, 'configuration', 'replaced', $version, [$module->module_key]);
        }
        app(ModuleRoleUpkeep::class)->reconcile($module, Organization::query()->findOrFail($organizationId));   // im Modul vergebene Rollen (#183, VM6)
    }

    /**
     * @return array{roles: array<string, array{gained: list<string>, lost: list<string>}>, updates: array<string, list<string>>, access: array{gained: list<string>, lost: list<string>}, assignable: array{gained: list<string>, lost: list<string>, granters_gained: list<string>, granters_lost: list<string>}, approval: bool}
     */
    private function impact(AccessConfiguration $configuration, ModuleAccessManifest $manifest): array
    {
        $own = $this->access->roles($configuration->organization_id);
        $published = $this->access->published($configuration->module, $configuration->organization_id);
        $before = OrganizationAccess::apply($manifest->access, $published, $own);
        $after = OrganizationAccess::apply($manifest->access, $configuration, $own);
        if ($published !== null && $configuration->accepts_update) {
            // übernommene Rechte innerhalb einer Modulrolle zählen als Gewinn, auch für die Unabhängigkeit (R15)
            $before['roles'] = ManifestRelease::filter($manifest->access, $published->released)['roles'] ?? [];
        }
        $updates = $published === null || ! $configuration->accepts_update ? []
            : AccessRole::withoutProposal(ManifestRelease::pending($manifest->access, $published->released), $manifest->access);
        $protected = fn (string $key): bool => self::isProtected($manifest->access, $key);
        $approval = isset($updates[ManifestRelease::TEMPLATE]) || isset($updates[ManifestRelease::PARENTS]);   // immer zu zweit (E74)
        foreach ($updates as $group => $abilities) {
            $approval = $approval || (! str_starts_with($group, '@') && array_filter($abilities, $protected) !== []);
        }
        $roles = [];
        foreach ([...RoleCatalog::assignable(), ...array_keys($own)] as $role) {
            $had = RoleMapping::abilities($before, $before['function_roles'], $role);
            $has = RoleMapping::abilities($after, $after['function_roles'], $role);
            $gained = array_values(array_diff($has, $had));
            $lost = array_values(array_diff($had, $has));
            if ($gained !== [] || $lost !== []) {
                $roles[$role] = ['gained' => $gained, 'lost' => $lost];
                // eine eigene Rolle der Schule gewinnt nie ein Recht ohne zweite Person (R15)
                $approval = $approval || array_filter($gained, $protected) !== [] || ($gained !== [] && isset($own[$role]));
            }
        }
        // neue Funktionsrollen mit Zugangsrolle: Personen erhalten damit ein Konto im Modul, darum immer zu zweit (GR3)
        $had = AccessRole::released($manifest->access, $published, $own);
        $has = AccessRole::released($manifest->access, $configuration, $own);
        $access = ['gained' => array_values(array_diff($has, $had)), 'lost' => array_values(array_diff($had, $has))];
        // vergebbare Rollen und das Recht, im Modul zu vergeben, immer zu zweit (#183, VM3, VM4)
        [$had, $has] = [AssignableRoles::released($manifest->access, $published), AssignableRoles::released($manifest->access, $configuration)];
        [$hadGranters, $hasGranters] = [AssignableRoles::granters($manifest->access, $published), AssignableRoles::granters($manifest->access, $configuration)];
        $assignable = ['gained' => array_values(array_diff($has, $had)), 'lost' => array_values(array_diff($had, $has)),
            'granters_gained' => array_values(array_diff($hasGranters, $hadGranters)), 'granters_lost' => array_values(array_diff($hadGranters, $hasGranters))];
        $approval = $approval || $access['gained'] !== [] || $assignable['gained'] !== [] || $assignable['granters_gained'] !== [] || $configuration->requested_by === null || $this->holdsGaining($configuration->organization_id, $configuration->requested_by, $roles);

        return ['roles' => $roles, 'updates' => $updates, 'access' => $access, 'assignable' => $assignable, 'approval' => $approval];
    }

    /**
     * Recht mit Freigabe, `sensitive` oder nicht `normal` (R15, FS9); Unklares gilt als geschützt.
     *
     * @param  array<string, mixed>  $access
     */
    public static function isProtected(array $access, string $key): bool
    {
        $ability = is_array($access['abilities'][$key] ?? null) ? $access['abilities'][$key] : [];

        return ($ability['protection'] ?? 'system') !== 'normal' || ($ability['sensitive'] ?? true) !== false || ($ability['approval'] ?? true) !== false;
    }

    /** @param  array<string, array{gained: list<string>, lost: list<string>}>  $roles */
    private function holdsGaining(string $organizationId, string $accountId, array $roles): bool
    {
        $gaining = array_keys(array_filter($roles, fn (array $change): bool => $change['gained'] !== []));

        return RoleAssignment::query()->where('organization_id', $organizationId)->where('account_id', $accountId)->whereIn('function_role', $gaining)
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->exists();
    }

    /** Inhalt, Basis, Manifest, freigegebener Stand und eigene Rollen (R40). */
    private function binding(AccessConfiguration $c, ModuleAccessManifest $manifest): string
    {
        return hash('sha256', (string) json_encode([$c->id, $c->base_version, RoleMapping::fingerprint($c->content), $manifest->fingerprint,
            $c->accepts_update, AccessManifest::fingerprint(OrganizationAccess::apply($manifest->access, $c, $this->access->roles($c->organization_id))),
            ...($c->assignable_release === null ? [] : [$c->assignable_release])]));   // nur dann: offene Entwürfe ohne diese Freigabe bleiben gebunden
    }

    private function assertBound(AccessConfiguration $c, ModuleAccessManifest $manifest): void
    {
        if ($c->binding === null || ! hash_equals($c->binding, $this->binding($c, $manifest))) {
            $this->refuse('Manifest, Vorlage oder eigene Rollen haben sich geändert. Bitte neu validieren und, wo nötig, neu freigeben (R40).');
        }
    }

    private function assertBase(AccessConfiguration $c): void
    {
        if (($this->access->published($c->module, $c->organization_id)->version ?? 0) !== $c->base_version) {
            $this->refuse('Inzwischen ist eine andere Version veröffentlicht. Bitte einen neuen Entwurf auf dieser Basis anlegen (R40).');
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, list<string>>  $content
     */
    private function assertValid(array $manifest, string $organizationId, array $content): void
    {
        $own = $this->access->roles($organizationId);
        $problems = RoleMapping::problems([...$manifest, CustomRole::MANIFEST_KEY => $own], $content);
        $moduleRoles = is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [];
        $accessRoles = AccessRole::names($manifest);
        foreach ($content as $role => $assigned) {
            if (array_intersect($accessRoles, $assigned) !== []) {
                $problems[] = "Rolle «{$role}»: Die Zugangsrolle steht nie in der Zuordnung; sie hat eine eigene Freigabe (GR3).";
            }
            // auch abgeleitete Rollen: Halt und eingeschränkte Bearbeitung nie an Verwaltung oder ICT (A7, E84 f)
            if (OrganizationAccess::neverSpecial($role, $own)
                && AccessRegister::grantsSpecial(['roles' => $moduleRoles, 'function_roles' => [$role => $assigned], CustomRole::MANIFEST_KEY => $own], $role)) {
                $problems[] = "Rolle «{$role}»: Halt und eingeschränkte Bearbeitung sind für diese Rolle nie zulässig (A7, E84 f).";
            }
        }
        if ($problems !== []) {
            $this->refuse(implode(' ', array_values(array_unique($problems))));
        }
    }

    /**
     * Freigabe der Zugangsrolle (GR3). Eine Erweiterung verlangt die Aufgabe der Schule und ihre Bestätigung, dass der
     * Datenschutzhinweis das Modul nennt, die Mitarbeitenden informiert sind und keine der Rollen an Lernende geht (GR7).
     *
     * @param  array<string, mixed>  $manifest
     * @param  array{for: list<string>, task: string, confirmed: bool}  $access
     * @return array{role: string, for: list<string>, task: string, order: string}|null
     */
    private function release(array $manifest, string $organizationId, ?AccessConfiguration $published, array $access, string $order): ?array
    {
        $for = array_values(array_unique($access['for']));
        if ($for === []) {
            return null;
        }
        $name = AccessRole::name($manifest) ?? $this->refuse('Dieses Modul führt keine Zugangsrolle (GR1).');
        $own = $this->access->roles($organizationId);
        foreach ($for as $role) {
            if (! AccessRole::releasable($manifest, $role, $own)) {
                $this->refuse("Rolle «{$role}»: Das Modul schlägt dafür keine Zugangsrolle vor (GR2, GR3).");
            }
        }
        sort($for);
        $before = $published?->access_release;
        $task = trim($access['task']);
        if (array_diff($for, AccessRole::released($manifest, $published, $own)) === [] && $before !== null) {
            return [...$before, 'for' => $for];   // nur weniger: keine neue Bestätigung nötig
        }
        if (! $access['confirmed'] || $task === '' || mb_strlen($task) > 200) {
            $this->refuse('Eine neue Freigabe der Zugangsrolle nennt die Aufgabe der Schule (1–200 Zeichen, keine Namen) und ihre Bestätigung: '
                .'Datenschutzhinweis nennt das Modul, Mitarbeitende sind informiert, keine der Rollen geht an Lernende (GR3, GR7).');
        }

        return ['role' => $name, 'for' => $for, 'task' => $task, 'order' => $order];
    }

    /**
     * Freigabe der Vergabe im Modul (#183, KONZEPT-ROLLEN §8m VM3, VM4, VM16). Eine Erweiterung verlangt die Aufgabe der Schule
     * und ihre Bestätigung der Voraussetzungen.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array{roles: list<string>, granters: list<string>, task: string, confirmed: bool}  $assignable
     * @return array{roles: list<string>, granters: list<string>, task: string, order: string}|null
     */
    private function assignableRelease(ConnectedModule $module, array $manifest, string $organizationId, ?AccessConfiguration $published, array $assignable, string $order): ?array
    {
        [$roles, $granters] = [array_values(array_unique($assignable['roles'])), array_values(array_unique($assignable['granters']))];
        if ($roles === [] && $granters === []) {
            return null;
        }
        if ($roles === [] || $granters === []) {
            $this->refuse('Die Freigabe nennt vergebbare Rollen und mindestens eine Funktionsrolle, die im Modul vergeben darf (VM3, VM4).');
        }
        if (! AccountForms::knowsSchool($module)) {
            $this->refuse('Dieses Modul führt die Schule nicht beim Konto; Rollen lassen sich dort nicht im Modul vergeben, bis dazu ein Entscheid vorliegt (VM8).');
        }
        $marked = AssignableRoles::marked($manifest) ?? $this->refuse('Dieses Modul kennzeichnet keine Rolle als im Modul vergebbar (assignable_roles, VM18).');
        foreach (array_diff($roles, $marked) as $role) {
            $this->refuse("Rolle «{$role}»: Das Modul kennzeichnet sie nicht als im Modul vergebbar (VM3, VM18).");
        }
        $own = $this->access->roles($organizationId);
        foreach ($granters as $role) {
            if (! AssignableRoles::mayGrant($role, $own)) {
                $this->refuse("Funktionsrolle «{$role}»: Das Recht, im Modul zu vergeben, geht nur an Mitarbeitende oder org_admin, nie an eine Rolle mit Leserecht auf das Sicherheitsprotokoll (VM4).");
            }
        }
        sort($roles);
        sort($granters);
        $before = $published?->assignable_release;
        if ($before !== null && array_diff($roles, $before['roles']) === [] && array_diff($granters, $before['granters']) === []) {
            return [...$before, 'roles' => $roles, 'granters' => $granters];   // nur weniger: keine neue Bestätigung nötig
        }
        $task = trim($assignable['task']);
        if (! $assignable['confirmed'] || $task === '' || mb_strlen($task) > 200) {
            $this->refuse('Eine neue Freigabe nennt die Aufgabe der Schule (1–200 Zeichen, keine Namen) und ihre Bestätigung: Folgenabschätzung, Verzeichnis und '
                .'Datenschutzhinweis sind nachgeführt, Mitarbeitende sind informiert, der Vertrag ist geprüft (VM16).');
        }

        return ['roles' => $roles, 'granters' => $granters, 'task' => $task, 'order' => $order];
    }

    /** Wer im Modul vergeben darf oder es mit dieser Version dürfte, genehmigt keine Änderung daran (VM3). */
    private function assertNoGranter(AccessConfiguration $c, Account $approver): void
    {
        $published = $this->access->published($c->module, $c->organization_id);
        if (($c->assignable_release ?? null) === ($published->assignable_release ?? null)) {
            return;
        }
        $granters = [...$c->assignable_release['granters'] ?? [], ...$published->assignable_release['granters'] ?? []];
        if (RoleAssignment::query()->where('organization_id', $c->organization_id)->where('account_id', $approver->id)->whereIn('function_role', $granters)
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->exists()) {
            $this->refuse('Wer in diesem Modul selbst vergeben darf, genehmigt die Freigabe dafür nicht (VM3).');
        }
    }

    /**
     * @template T
     *
     * @param  list<string>  $from
     * @param  callable(AccessConfiguration, ModuleAccessManifest): T  $change
     * @return T
     */
    private function step(AccessConfiguration $configuration, array $from, string $order, string $operator, callable $change): mixed
    {
        return DB::transaction(function () use ($configuration, $from, $order, $operator, $change): mixed {
            $manifest = $this->manifest($configuration->module);
            $row = $this->hold($configuration->organization_id, $configuration->module)->firstWhere('id', $configuration->id);
            if ($row === null || ! in_array($row->state, $from, true)) {
                $this->refuse('Dieser Schritt ist im jetzigen Zustand der Version nicht möglich.');
            }
            $row->forceFill(['order_reference' => $order, 'operator' => $operator]);

            return $change($row, $manifest);
        });
    }

    /** Freigegebene Fassung, Fassungen des Moduls gesperrt: Freigabe und Veröffentlichung laufen nacheinander. */
    private function manifest(ConnectedModule $module): ModuleAccessManifest
    {
        ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->lockForUpdate()->get();

        return $this->register->current($module) ?? $this->refuse('Für dieses Modul ist noch kein Berechtigungsmanifest freigegeben.');
    }

    /** @return Collection<int, AccessConfiguration> */
    private function hold(string $organizationId, ConnectedModule $module)
    {
        return AccessConfiguration::query()->where('organization_id', strtolower($organizationId))->where('module_id', $module->id)
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** @return list<string> Organisationen, denen eine Instanz des Moduls zugeordnet ist */
    private function organizations(ConnectedModule $module): array
    {
        return array_values(DB::table('module_instance_organizations')->join('module_instances', 'module_instances.id', '=', 'module_instance_organizations.instance_id')
            ->where('module_instances.module_id', $module->id)->distinct()->orderBy('module_instance_organizations.organization_id')
            ->pluck('module_instance_organizations.organization_id')->map(fn ($id) => strtolower((string) $id))->all());
    }

    private function assertMember(string $organizationId, Account $account, string $label): void
    {
        if (! Membership::query()->where('account_id', $account->id)->where('organization_id', $organizationId)->where('status', Membership::CONFIRMED)->exists()) {
            $this->refuse("{$label} hat keine bestätigte Zugehörigkeit zu dieser Organisation (I14).");
        }
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_configuration', $message);
    }
}
