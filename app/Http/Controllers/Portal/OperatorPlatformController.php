<?php

namespace App\Http\Controllers\Portal;

use App\Access\AccessRegister;
use App\Access\PlatformAssignments;
use App\Access\PlatformManifest;
use App\Models\ConnectedModule;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use App\Portal\PortalDates;
use App\Portal\PortalRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Plattformrollen (#188, E41, E88): Vergabe an Betreiberpersonen je Modul, immer befristet; die Regeln liegen in {@see PlatformAssignments}. */
final class OperatorPlatformController extends PortalController
{
    public function index(AccessRegister $register): Response
    {
        $me = $this->context->account()->id;
        $rows = PlatformAssignment::query()->with(['module', 'account'])->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where('valid_until', '>', now())->orderBy('created_at')->get();
        $modules = [];
        foreach (ConnectedModule::query()->active()->orderBy('module_key')->get() as $module) {
            $access = $register->current($module)->access ?? [];
            $roles = PlatformManifest::roles($access);
            if ($roles !== []) {
                $light = PlatformManifest::lightRoles($access);
                $modules[] = ['key' => $module->module_key, 'name' => PortalRoles::moduleName($module), 'roles' => array_map(fn (string $r): array => ['key' => $r, 'light' => in_array($r, $light, true),
                    'rights' => PortalRoles::rightsOf($access, [$r])], $roles)];
            }
        }
        $this->context->recordOperator('platform_role.list', null, ['module' => null, 'count' => $rows->count()]);

        return Inertia::render('operator/platform', [
            'assignments' => $rows->map(fn (PlatformAssignment $a): array => ['id' => $a->id, 'module' => PortalRoles::moduleName($a->module), 'person' => self::name($a->account), 'role' => $a->role,
                'light' => $a->tier === PlatformAssignment::LIGHT, 'state' => $a->state, 'until' => PortalDates::lastDay($a->valid_until), 'review_due' => PortalDates::show(PlatformAssignments::reviewDue($a)),
                'review_soon' => OperatorController::reviewSoon($a), 'sighted' => $a->sighted_at !== null, 'self' => $a->account_id === $me, 'own_request' => $a->requested_by === $me])->all(),
            'modules' => $modules,
        ]);
    }

    public function store(Request $request, PlatformAssignments $platform): RedirectResponse
    {
        $data = $request->validate(['module' => ['required', 'string', 'max:60'], 'role' => ['required', 'string', 'max:120'], 'account' => ['required', 'string', 'max:254'], 'until' => ['required', 'date_format:Y-m-d'],
            'light' => ['boolean'], 'order' => OperatorController::order()], [...OperatorController::ORDER_MESSAGES, 'module.required' => 'Bitte ein Modul wählen.', 'role.required' => 'Bitte eine Rolle wählen.',
                'account.required' => 'Bitte das Konto angeben.', 'until.required' => 'Plattformrollen sind immer befristet. Bitte den letzten Tag angeben.']);
        $module = ConnectedModule::query()->active()->where('module_key', $data['module'])->firstOrFail();

        return $this->attempt('platform_role.request', function () use ($data, $module, $platform): string {
            $account = OperatorController::account($data['account']);
            $until = PortalDates::until($data['until']);
            abort_if($until === null, 422);
            $action = ($data['light'] ?? false) ? 'grant' : 'request';

            return DB::transaction(function () use ($action, $platform, $module, $account, $data, $until): string {
                $arguments = [$module, $account, $data['role'], $until, $this->context->account(), $data['order'], $this->context->operatorCode()];
                $result = $action === 'grant' ? $platform->grant(...$arguments) : $platform->request(...$arguments);
                $this->log($action, $result, $data['order']);

                return $result->state === RoleAssignment::REQUESTED ? 'Beantragt. Eine zweite Betreiberperson muss bestätigen.' : 'Vergeben. Der Betrieb sichtet die Vergabe nachträglich.';
            });
        });
    }

    public function act(Request $request, string $assignment, string $action, PlatformAssignments $platform): RedirectResponse
    {
        $current = PlatformAssignment::query()->with('module')->findOrFail($assignment);
        $order = (string) $request->validate(['order' => OperatorController::order()], OperatorController::ORDER_MESSAGES)['order'];

        return $this->attempt("platform_role.{$action}", function () use ($current, $action, $order, $platform): string {
            $by = $this->context->account();
            $operator = $this->context->operatorCode();
            DB::transaction(function () use ($platform, $current, $action, $order, $by, $operator): void {
                $result = match ($action) {
                    'approve' => $platform->approve($current, $by, $order, $operator),
                    'sight' => $platform->sight($current, $by, $order, $operator),
                    'review' => $platform->review($current, $by, $order, $operator),
                    'resume' => $platform->resume($current, $by, $order, $operator),
                    'reject' => $platform->reject($current, $order, $operator),
                    'suspend' => $platform->suspend($current, $order, $operator),
                    'revoke' => $platform->revoke($current, $order, $operator),
                    default => abort(404),
                };
                $this->log($action, $result, $order);
            });

            return match ($action) {
                'approve' => 'Plattformrolle bestätigt.',
                'sight' => 'Vergabe gesichtet.',
                'review' => 'Überprüfung bestätigt.',
                'resume' => 'Sperre aufgehoben.',
                'reject' => 'Antrag abgelehnt.',
                'suspend' => 'Plattformrolle gesperrt.',
                default => 'Plattformrolle entzogen.',
            };
        });
    }

    private function log(string $action, PlatformAssignment $a, string $order): void
    {
        $this->context->recordOperator("platform_role.{$action}", null, ['assignment_id' => $a->id, 'module' => $a->module->module_key, 'account_id' => $a->account_id, 'role' => $a->role, 'tier' => $a->tier,
            'state' => $a->state, 'by' => $this->context->account()->id, 'order' => $order]);
    }
}
