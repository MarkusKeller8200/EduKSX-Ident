<?php

namespace App\Http\Controllers\Portal;

use App\Access\AccessRegister;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Modules\ModuleDirectory;
use App\Portal\PortalDates;
use App\Portal\PortalRoles;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Module im Betreiberbereich (#188): erfassen, Steckbrief auffrischen, Berechtigungen freigeben, abschalten. Schlüssel
 * ausstellen und wechseln bleibt beim Befehl `ident:module`: Schlüssel gehören nicht in den Browser.
 */
final class OperatorModulesController extends PortalController
{
    public function index(AccessRegister $register, ModuleDirectory $directory): Response
    {
        $connected = ConnectedModule::query()->where('key_pending', false)->pluck('module_key')->all();

        return Inertia::render('operator/modules', ['modules' => ConnectedModule::query()->orderBy('module_key')->get()->map(fn (ConnectedModule $m): array => ['key' => $m->module_key,
            'name' => PortalRoles::moduleName($m), 'version' => is_string($m->manifest['version'] ?? null) ? $m->manifest['version'] : null, 'active' => $m->active, 'fetched_at' => PortalDates::show($m->manifest_fetched_at),
            'released' => $register->current($m) !== null, 'waiting' => count($register->pending($m)), 'key_pending' => $m->key_pending])->all(),
            'free' => array_values(array_diff($directory->registeredKeys(), $connected))]);
    }

    /** Erfassen ohne Schlüssel und abgeschaltet; den Schlüssel stellt nur der Befehl aus. */
    public function store(Request $request, ModuleDirectory $directory): RedirectResponse
    {
        $data = $request->validate(['module' => ['required', 'string', 'max:60'], 'url' => ['required', 'string', 'max:200', 'url:https,http']],
            ['module.required' => 'Bitte ein Modul wählen.', 'url.required' => 'Bitte die Adresse des Moduls angeben.', 'url.url' => 'Bitte eine Adresse mit https:// angeben.', 'url.max' => 'Die Adresse ist zu lang.']);

        return $this->attempt('module.add', function () use ($data, $directory): string {
            $m = $directory->prepare($data['module'], $data['url']);
            $this->context->recordOperator('module.added', null, ['module' => $m->module_key, 'url' => $m->base_url]);

            return 'Modul erfasst. Als Nächstes braucht es den Schlüssel.';
        }, route('portal.operator.module', $data['module']));
    }

    public function show(string $module, AccessRegister $register): Response
    {
        $m = $this->module($module);
        $current = $register->current($m);

        return Inertia::render('operator/module', [
            'module' => ['key' => $m->module_key, 'name' => PortalRoles::moduleName($m), 'version' => is_string($m->manifest['version'] ?? null) ? $m->manifest['version'] : null, 'active' => $m->active, 'key_pending' => $m->key_pending,
                'url' => $m->base_url, 'fetched_at' => PortalDates::show($m->manifest_fetched_at), 'released_at' => PortalDates::show($current?->approved_at)],
            'pending' => array_map(function (ModuleAccessManifest $p) use ($register, $m, $current): array {
                $gains = $register->platformGains($m, $p);

                return ['fingerprint' => $p->fingerprint, 'created_at' => PortalDates::show($p->created_at), 'changes' => self::changes($current->access ?? [], $p->access),
                    'gains' => array_map(fn (string $role, array $abilities): array => ['role' => $role, 'rights' => self::labels($p->access, $abilities)], array_keys($gains), $gains),
                    'requested' => $p->requested_at === null ? null : ['at' => PortalDates::show($p->requested_at), 'by' => $p->requested_operator, 'own' => $p->requested_by === $this->context->account()->id]];
            }, $register->pending($m)),
        ]);
    }

    public function refresh(string $module, ModuleDirectory $directory): RedirectResponse
    {
        $m = $this->module($module);

        return $this->attempt('module.refresh', function () use ($m, $directory): string {
            $directory->refresh($m);
            $this->context->recordOperator('module.refreshed', null, ['module' => $m->module_key]);

            return 'Steckbrief aufgefrischt.';
        });
    }

    public function activate(Request $request, string $module, ModuleDirectory $directory): RedirectResponse
    {
        $m = $this->module($module);
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];

        return $this->attempt('module.activate', function () use ($m, $active, $directory): string {
            DB::transaction(function () use ($m, $active, $directory): void {
                $directory->setActive($m, $active);
                $this->context->recordOperator($active ? 'module.activated' : 'module.deactivated', null, ['module' => $m->module_key]);
            });

            return $active ? 'Modul eingeschaltet.' : 'Modul abgeschaltet. Es erhält keine Ereignisse mehr.';
        });
    }

    /** Fassung der Berechtigungen freigeben, beantragen, bestätigen oder ablehnen (FS9). */
    public function access(Request $request, string $module, string $action, AccessRegister $register): RedirectResponse
    {
        $m = $this->module($module);
        $data = $request->validate(['fingerprint' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'], 'order' => OperatorController::order()], OperatorController::ORDER_MESSAGES);

        return $this->attempt("module.access.{$action}", function () use ($m, $action, $data, $register): string {
            return DB::transaction(function () use ($m, $action, $data, $register): string {
                [$by, $operator, $fingerprint] = [$this->context->account(), $this->context->operatorCode(), $data['fingerprint']];
                $release = ModuleAccessManifest::query()->where('module_id', $m->id)->where('fingerprint', $fingerprint)->first() ?? throw new ProblemException(404, 'unknown_release', 'Diese Fassung gibt es nicht mehr.');
                $details = ['module' => $m->module_key, 'fingerprint' => $fingerprint, 'by' => $by->id, 'order' => $data['order']];
                if ($action === 'approve') {
                    $gains = $register->platformGains($m, $release);
                    if ($gains !== []) {
                        $register->request($m, $fingerprint, $by, $operator);
                        $this->context->recordOperator('module.access_requested', null, [...$details, 'roles' => array_keys($gains), 'marked' => AccessRegister::marked($gains)]);

                        return 'Beantragt. Eine zweite Betreiberperson muss die Fassung bestätigen.';
                    }
                    $register->approve($m, $fingerprint, $operator);
                } elseif ($action === 'confirm') {
                    $details += $register->confirm($m, $fingerprint, $by, $operator);
                } else {
                    $register->reject($m, $fingerprint);
                    $this->context->recordOperator('module.access_rejected', null, $details);

                    return 'Antrag abgelehnt.';
                }
                $this->context->recordOperator('module.access_approved', null, $details);

                return 'Fassung freigegeben. Sie gilt ab sofort.';
            });
        });
    }

    private function module(string $key): ConnectedModule
    {
        return ConnectedModule::query()->where('module_key', $key)->firstOrFail();
    }

    /**
     * Was sich gegenüber der geltenden Fassung ändert, je Modulrolle.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{role: string, gained: list<string>, lost: list<string>}>
     */
    private static function changes(array $before, array $after): array
    {
        $out = [];
        $old = (array) ($before['roles'] ?? []);
        $new = (array) ($after['roles'] ?? []);
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $role) {
            $gained = array_values(array_diff((array) ($new[$role] ?? []), (array) ($old[$role] ?? [])));
            $lost = array_values(array_diff((array) ($old[$role] ?? []), (array) ($new[$role] ?? [])));
            if ($gained !== [] || $lost !== []) {
                $out[] = ['role' => (string) $role, 'gained' => self::labels($after, $gained), 'lost' => self::labels($before, $lost)];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $access
     * @param  array<int, mixed>  $abilities
     * @return list<string>
     */
    private static function labels(array $access, array $abilities): array
    {
        return array_values(array_map(fn (mixed $a): string => is_string($access['abilities'][$a]['label'] ?? null) ? $access['abilities'][$a]['label'] : (string) $a, $abilities));
    }
}
