<?php

namespace App\Http\Controllers\Portal;

use App\Access\AssignableRoles;
use App\Access\ModuleRoles;
use App\Models\ConnectedModule;
use App\Models\ModuleAssignment;
use App\Models\RoleSuspension;
use App\Portal\PortalContext;
use App\Portal\PortalModuleRoles;
use App\Portal\PortalOperators;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rollen, die in einem Modul vergeben oder ausgesetzt sind (#183, KONZEPT-ROLLEN §8m VM5, VM9, VM13): bestätigen, ablehnen,
 * beenden und sichten. Vergeben und aussetzen geht nur im Modul mit dem Beleg der handelnden Person.
 */
final class ModuleRolesController extends PortalController
{
    public function index(PortalModuleRoles $roles): Response
    {
        return Inertia::render('school/module-roles', [
            'rows' => $roles->rows($this->actor(...)),
            'acts' => $roles->acts($this->actor(...)),
            'enabled' => AssignableRoles::enabled(),
            'days' => ModuleRoles::SIGHT_DAYS,
        ]);
    }

    public function act(Request $request, string $kind, string $id, string $action, ModuleRoles $roles, PortalModuleRoles $view): RedirectResponse
    {
        /** @var array{seen?: ?string} $data */
        $data = $request->validate(['seen' => ['nullable', 'string', 'max:64']]);
        $row = $kind === 'zuweisung' ? $this->own(ModuleAssignment::class, $id) : $this->own(RoleSuspension::class, $id);
        $suspension = $row instanceof RoleSuspension;

        return $this->attempt("module_role.{$action}", function () use ($row, $action, $roles, $view, $suspension, $data): string {
            if ($action === 'withdraw' && ! in_array($row->state, [ModuleAssignment::REQUESTED], true) && $row->account_id !== $this->context->account()->id && ! $view->mayWithdraw($row)) {
                throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
            }
            $step = [$row, $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL];
            match ($action) {
                'approve' => $roles->approve(...[...$step, (string) ($data['seen'] ?? '')]),
                'reject' => $roles->reject(...$step),
                default => $roles->withdraw(...$step),
            };

            return match ($action) {
                'approve' => $suspension ? 'Bestätigt. Die Rolle ist ab sofort ausgesetzt.' : 'Bestätigt. Die Rolle gilt ab sofort.',
                'reject' => 'Antrag abgelehnt.',
                default => $suspension ? 'Aussetzung aufgehoben. Die Rolle gilt in wenigen Minuten wieder.' : 'Rolle entzogen.',
            };
        });
    }

    public function sight(Request $request, string $module, ModuleRoles $roles): RedirectResponse
    {
        /** @var array{steps: list<string>} $data */
        $data = $request->validate(['steps' => ['required', 'array', 'max:'.PortalModuleRoles::SHOWN], 'steps.*' => ['uuid']]);
        $current = ConnectedModule::query()->where('module_key', $module)->firstOrFail();

        return $this->attempt('module_role.sight', function () use ($current, $roles, $data): string {
            $count = $roles->sight($current, $this->context->organization(), $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL,
                array_map(strtolower(...), $data['steps']));

            return $count === 1 ? 'Ein Schritt gesichtet.' : "{$count} Schritte gesichtet.";
        });
    }
}
