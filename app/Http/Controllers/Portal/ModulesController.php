<?php

namespace App\Http\Controllers\Portal;

use App\Access\AccessConfigurations;
use App\Access\AccessRegister;
use App\Access\AccessRole;
use App\Access\AssignableRoles;
use App\Access\OrganizationAccess;
use App\Access\PlatformManifest;
use App\Instances\AccountForms;
use App\Models\AccessConfiguration;
use App\Models\ConnectedModule;
use App\Models\RoleAssignment;
use App\Portal\PortalContext;
use App\Portal\PortalDates;
use App\Portal\PortalMessage;
use App\Portal\PortalOperators;
use App\Portal\PortalRoles;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Zuordnung je Modul (#187): Welche Funktionsrolle gibt welche Modulrollen? Entwurf, Wirkung ansehen, wo nötig Freigabe
 * durch eine zweite Person, veröffentlichen. Die Regeln und die Berechnung der Wirkung liegen in {@see AccessConfigurations}.
 */
final class ModulesController extends PortalController
{
    public function index(OrganizationAccess $access, AccessConfigurations $configurations): Response
    {
        $id = $this->context->organizationId();
        $modules = [];
        foreach (ConnectedModule::query()->active()->orderBy('module_key')->get() as $module) {
            $effective = $access->for($module, $id);
            $published = $access->published($module, $id);
            $modules[] = ['key' => $module->module_key, 'name' => PortalRoles::moduleName($module), 'ready' => $effective !== null,
                'custom' => count($published->content ?? []), 'waiting' => $effective === null ? 0 : count($configurations->waiting($module, $id)),
                'open' => AccessConfiguration::query()->where('organization_id', $id)->where('module_id', $module->id)->whereIn('state', AccessConfiguration::OPEN)->exists()];
        }

        return Inertia::render('school/modules', ['modules' => $modules]);
    }

    public function show(string $module, OrganizationAccess $access, AccessConfigurations $configurations, AccessRegister $register): Response
    {
        $id = $this->context->organizationId();
        $current = $this->module($module);
        $effective = $access->for($current, $id);
        abort_if($effective === null, 404);
        $manifest = $register->current($current)->access ?? [];
        $published = $access->published($current, $id);
        $custom = $published->content ?? [];
        /** @var array<string, list<string>> $mapping */
        $mapping = $effective['function_roles'];
        $accessRoles = AccessRole::names($manifest);
        $moduleRoles = array_values(array_filter(array_map(strval(...), array_keys((array) ($manifest['roles'] ?? []))), fn (string $r): bool => ! in_array($r, $accessRoles, true)
            && ! $this->platformRole($manifest, $r)));
        $keys = array_values(array_unique([...array_keys($mapping), ...array_keys($custom), ...array_column($this->roles->options($id), 'key')]));
        $open = AccessConfiguration::query()->where('organization_id', $id)->where('module_id', $current->id)->whereIn('state', AccessConfiguration::OPEN)->orderByDesc('version')->get();

        return Inertia::render('school/module', [
            'module' => ['key' => $current->module_key, 'name' => PortalRoles::moduleName($current), 'version' => $published?->version, 'published_at' => PortalDates::show($published?->published_at)],
            'moduleRoles' => array_map(fn (string $r): array => ['key' => $r, 'rights' => PortalRoles::rightsOf($manifest, [$r])], $moduleRoles),
            'rows' => array_map(fn (string $role): array => ['role' => $role, 'label' => $this->roles->label($role, $id), 'area' => PortalRoles::area($role),
                'module_roles' => array_values(array_diff((array) ($mapping[$role] ?? []), $accessRoles)), 'custom' => array_key_exists($role, $custom)], $keys),
            'waiting' => $this->updates($configurations->waiting($current, $id), $manifest),
            'drafts' => $open->map(fn (AccessConfiguration $c): array => ['id' => $c->id, 'version' => $c->version, 'state' => $c->state, 'needs_approval' => $c->needs_approval,
                'requested_by' => $this->actor($c->requested_by), 'own' => $c->requested_by === $this->context->account()->id, 'created_at' => PortalDates::show($c->created_at)])->all(),
            'accessRole' => AccessRole::name($manifest) === null ? null : ['released' => AccessRole::released($manifest, $published, $access->roles($id)), 'task' => $published->access_release['task'] ?? '',
                'options' => array_values(array_map(fn (string $r): array => ['value' => $r, 'label' => $this->roles->label($r, $id)], array_filter($keys, fn (string $r): bool => AccessRole::releasable($manifest, $r, $access->roles($id)))))],
            'assignable' => $this->assignable($current, $manifest, $published, $keys, $access->roles($id)),
        ]);
    }

    public function draft(Request $request, string $module, AccessConfigurations $configurations): RedirectResponse
    {
        $current = $this->module($module);
        $data = $request->validate(['changes' => ['array', 'max:200'], 'changes.*' => ['nullable', 'array', 'max:50'], 'changes.*.*' => ['string', 'max:100'],
            'template' => ['array', 'max:200'], 'template.*' => ['string', 'max:120'], 'accept_update' => ['boolean'],
            'access' => ['nullable', 'array'], 'access.for' => ['array', 'max:200'], 'access.for.*' => ['string', 'max:120'], 'access.task' => ['nullable', 'string', 'max:200'], 'access.confirmed' => ['boolean'],
            'assignable' => ['nullable', 'array'], 'assignable.roles' => ['array', 'max:200'], 'assignable.roles.*' => ['string', 'max:100'], 'assignable.granters' => ['array', 'max:200'],
            'assignable.granters.*' => ['string', 'max:120'], 'assignable.task' => ['nullable', 'string', 'max:200'], 'assignable.confirmed' => ['boolean']]);
        $access = isset($data['access']) ? ['for' => array_values($data['access']['for'] ?? []), 'task' => (string) ($data['access']['task'] ?? ''), 'confirmed' => (bool) ($data['access']['confirmed'] ?? false)] : null;
        $assignable = isset($data['assignable']) ? ['roles' => array_values($data['assignable']['roles'] ?? []), 'granters' => array_values($data['assignable']['granters'] ?? []),
            'task' => (string) ($data['assignable']['task'] ?? ''), 'confirmed' => (bool) ($data['assignable']['confirmed'] ?? false)] : null;
        $changes = array_map(fn (?array $roles): array => array_values($roles ?? []), $data['changes'] ?? []);
        foreach ($data['template'] ?? [] as $role) {
            $changes[$role] = null;
        }
        $created = null;
        $response = $this->attempt('config.draft', function () use ($current, $configurations, $changes, $data, $access, $assignable, &$created): string {
            $this->assertMay(AccessAdministration::MAPPINGS_UPDATE);
            if ($changes === [] && $access === null && $assignable === null && ! ($data['accept_update'] ?? false)) {
                throw new ProblemException(422, 'nothing_changed', 'Es ist nichts geändert.');
            }
            DB::transaction(function () use ($current, $configurations, $changes, $data, $access, $assignable, &$created): void {
                $draft = $configurations->draft($this->context->organization(), $current, $changes, (bool) ($data['accept_update'] ?? false), $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL, $access, $assignable);
                $configurations->validate($draft, $draft->order_reference, PortalOperators::SCHOOL);
                $this->log('draft', $draft);
                $created = $draft->id;
            });

            return 'Entwurf gespeichert. Bitte die Wirkung prüfen.';
        });

        return $created === null ? $response : $response->setTargetUrl(route('portal.config', $created));
    }

    public function configuration(string $configuration, AccessConfigurations $configurations, AccessRegister $register): Response
    {
        $id = $this->context->organizationId();
        $current = $this->own(AccessConfiguration::class, $configuration);
        $module = $current->module;
        $open = in_array($current->state, AccessConfiguration::OPEN, true);
        $impact = null;
        $outdated = null;
        if ($open) {
            try {
                $impact = $configurations->preview($current);
            } catch (ProblemException $e) {
                $outdated = PortalMessage::clean($e->getMessage());
            }
        }
        $manifest = $register->current($module)->access ?? [];

        return Inertia::render('school/configuration', [
            'configuration' => ['id' => $current->id, 'version' => $current->version, 'state' => $current->state, 'requested_by' => $this->actor($current->requested_by),
                'own' => $current->requested_by === $this->context->account()->id, 'created_at' => PortalDates::show($current->created_at), 'open' => $open, 'needs_approval' => $current->needs_approval],
            'module' => ['key' => $module->module_key, 'name' => PortalRoles::moduleName($module)],
            'impact' => $impact === null ? null : ['approval' => $impact['approval'] || $current->needs_approval, 'access' => array_map(fn (array $roles): array => array_map(fn (string $r): string => $this->roles->label($r, $id), $roles), $impact['access']),
                'task' => $current->access_release['task'] ?? null, 'updates' => $this->updates($impact['updates'], $manifest),
                'assignable' => [...$impact['assignable'], 'granters_gained' => $this->names($impact['assignable']['granters_gained']), 'granters_lost' => $this->names($impact['assignable']['granters_lost']),
                    'task' => $current->assignable_release['task'] ?? null],
                'roles' => array_map(fn (string $role, array $change): array => ['role' => $this->roles->label($role, $id), 'gained' => self::labels($manifest, $change['gained']), 'lost' => self::labels($manifest, $change['lost']),
                    'people' => $this->holders($role)], array_keys($impact['roles']), $impact['roles'])],
            'outdated' => $outdated,
        ]);
    }

    public function act(string $configuration, string $action, AccessConfigurations $configurations): RedirectResponse
    {
        $current = $this->own(AccessConfiguration::class, $configuration);
        $order = PortalContext::reference();
        $steps = [
            'submit' => ['Zur Genehmigung gegeben. Eine zweite Person entscheidet.', AccessAdministration::MAPPINGS_UPDATE, fn () => $configurations->submit($current, $order, PortalOperators::SCHOOL)],
            'publish' => ['Zuordnung veröffentlicht. Sie gilt ab sofort.', AccessAdministration::MAPPINGS_UPDATE, fn () => $configurations->publish($current, $order, PortalOperators::SCHOOL)],
            'discard' => ['Entwurf verworfen.', AccessAdministration::MAPPINGS_UPDATE, fn () => $configurations->reject($current, $order, PortalOperators::SCHOOL)],
            'approve' => ['Genehmigt und veröffentlicht. Die Zuordnung gilt ab sofort.', AccessAdministration::APPROVALS_APPROVE, function () use ($configurations, $current, $order): void {
                $configurations->approve($current, $this->context->account(), $order, PortalOperators::SCHOOL);
                $configurations->publish($current->refresh(), $order, PortalOperators::SCHOOL);
            }],
            'reject' => ['Änderung abgelehnt.', AccessAdministration::APPROVALS_APPROVE, fn () => $configurations->reject($current, $order, PortalOperators::SCHOOL)],
        ];
        abort_unless(isset($steps[$action]), 404);
        $step = $steps[$action];

        return $this->attempt("config.{$action}", function () use ($step, $action, $current): string {
            $this->assertMay($step[1]);
            DB::transaction(function () use ($step, $action, $current): void {
                $step[2]();
                $this->log($action, $current);
            });

            return $step[0];
        });
    }

    /**
     * Freigabe der Vergabe im Modul (#183, VM3, VM4): Welche Rollen lassen sich dort vergeben, und wer darf es? Null, wo es
     * nichts zu zeigen gibt.
     *
     * @param  array<string, mixed>  $manifest
     * @param  list<string>  $functions
     * @param  array<string, string>  $own
     * @return array{roles: list<string>, granters: list<string>, task: string, role_options: list<array{value: string, label: string}>, granter_options: list<array{value: string, label: string}>}|null
     */
    private function assignable(ConnectedModule $module, array $manifest, ?AccessConfiguration $published, array $functions, array $own): ?array
    {
        $release = $published?->assignable_release;
        $marked = AssignableRoles::enabled() && AccountForms::knowsSchool($module) ? (AssignableRoles::marked($manifest) ?? []) : [];
        if ($release === null && $marked === []) {
            return null;
        }

        return ['roles' => $release['roles'] ?? [], 'granters' => $release['granters'] ?? [], 'task' => $release['task'] ?? '',
            'role_options' => array_map(fn (string $r): array => ['value' => $r, 'label' => $r], array_values(array_unique([...$marked, ...$release['roles'] ?? []]))),
            'granter_options' => array_map(fn (string $r): array => ['value' => $r, 'label' => $this->roles->label($r, $this->context->organizationId())],
                array_values(array_unique([...array_filter($functions, fn (string $r): bool => AssignableRoles::mayGrant($r, $own)), ...$release['granters'] ?? []])))];
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    private function names(array $roles): array
    {
        return array_map(fn (string $r): string => $this->roles->label($r, $this->context->organizationId()), $roles);
    }

    private function log(string $action, AccessConfiguration $c): void
    {
        $this->context->record("config.{$action}", ['type' => 'configuration', 'id' => (string) $c->id], ['module_id' => $c->module_id, 'version' => $c->version]);
    }

    private function assertMay(string $right): void
    {
        if (! $this->context->can($right)) {
            throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
        }
    }

    private function module(string $key): ConnectedModule
    {
        return ConnectedModule::query()->active()->where('module_key', $key)->firstOrFail();
    }

    private function holders(string $role): int
    {
        return RoleAssignment::query()->where('organization_id', $this->context->organizationId())->where('function_role', $role)->where('state', RoleAssignment::ACTIVE)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))->distinct()->count('account_id');
    }

    /** @param  array<string, mixed>  $manifest */
    private function platformRole(array $manifest, string $role): bool
    {
        return in_array($role, PlatformManifest::roles($manifest), true);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private static function labels(array $manifest, array $abilities): array
    {
        return array_map(fn (string $a): string => is_string($manifest['abilities'][$a]['label'] ?? null) ? $manifest['abilities'][$a]['label'] : $a, $abilities);
    }

    /**
     * Wartende Änderungen einer neuen Modulfassung in Worten.
     *
     * @param  array<string, list<string>>  $updates
     * @param  array<string, mixed>  $manifest
     * @return list<array{title: string, items: list<string>}>
     */
    private function updates(array $updates, array $manifest): array
    {
        $out = [];
        foreach ($updates as $group => $items) {
            $out[] = ['title' => match ($group) {
                '@template' => 'Neue Zuordnungen in der Vorlage',
                '@parents' => 'Neue übergeordnete Rollen',
                default => "Neue oder geänderte Rechte in «{$group}»",
            }, 'items' => str_starts_with($group, '@') ? array_map(function (string $item): string {
                [$role, $moduleRole] = [...explode('/', $item, 2), null];

                return $this->roles->label((string) $role, $this->context->organizationId()).($moduleRole === null ? '' : " → {$moduleRole}");
            }, $items) : self::labels($manifest, $items)];
        }

        return $out;
    }
}
