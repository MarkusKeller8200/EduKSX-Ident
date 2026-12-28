<?php

namespace App\Console\Commands;

use App\Access\AssignableRoles;
use App\Access\ModulePeople;
use App\Access\ModuleRoleRefused;
use App\Access\ModuleRoles;
use App\Access\ModuleRoleUpkeep;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAssignment;
use App\Models\Organization;
use App\Models\RoleSuspension;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Im Modul vergebene Rollen (#183): die Schritte der Rechteverwaltung der Schule, wo das Schulportal nicht freigeschaltet ist
 * (sonst Seite «Rollen im Modul»). Nur auf schriftlichen Auftrag (HI12); `--by` nennt das Konto der Person, die in der Schule entschieden hat. Vergeben und
 * aussetzen kann der Befehl bewusst nicht: Das geht nur im Modul mit dem Beleg der handelnden Person.
 *
 *     php artisan ident:module-role list --org=<ID> --module=registry --order=… [--account=<Konto-ID>]     (protokolliert)
 *     php artisan ident:module-role approve|reject <ID> --by=<Konto-ID> --order=SCH-2027-3    (Antrag oder ruhende Zuweisung)
 *     php artisan ident:module-role revoke|resume <ID> --by=<Konto-ID> --order=…              (Zuweisung bzw. Aussetzung)
 *     php artisan ident:module-role acts --org=<ID> --module=registry --order=…                (zu sichten; protokolliert)
 *     php artisan ident:module-role sight --org=<ID> --module=registry --by=<Konto-ID> --order=…
 *     php artisan ident:module-role person --org=<ID> --account=<Konto-ID> --order=…    (Auskunft dieser Schule an die Person, nie mit handelnden Konten)
 *     php artisan ident:module-role maintain                                 (alle 5 Minuten: Abläufe, Ende, Fristen)
 */
final class ManageModuleRoles extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:module-role {action : list, approve, reject, revoke, resume, acts, sight, person, maintain}
        {id? : ID der Zuweisung, der Aussetzung oder des Antrags (approve, reject, revoke, resume)}
        {--org= : Organisation} {--module= : Modul} {--account= : Konto (list, person)}
        {--by= : Konto der Person, die in der Schule entschieden hat}
        {--order= : Referenz des schriftlichen Auftrags der Schule} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Im Modul vergebene Rollen: genehmigen, entziehen, aufheben und sichten (nur auf schriftlichen Auftrag)';

    public function handle(ModuleRoles $roles, ModuleRoleUpkeep $upkeep): int
    {
        $action = (string) $this->argument('action');
        if ($this->operator() === null) {
            return self::INVALID;
        }
        if ($action === 'maintain') {
            ['changed' => $changed, 'deleted' => $deleted] = $upkeep->maintain();
            $this->info("Modulrollen: {$changed} beendet oder ruhend, {$deleted} nach Frist gelöscht.");

            return self::SUCCESS;
        }
        try {
            $order = (string) $this->option('order');
            if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
                return $this->reject('--order fehlt: Referenz des schriftlichen Auftrags (1–100 Zeichen, keine Namen).');
            }

            return match ($action) {
                'approve', 'reject', 'revoke', 'resume' => $this->decide($roles, $action, $order),
                'list' => $this->list($order),
                'acts' => $this->acts($order),
                'sight' => $this->sight($roles, $order),
                'person' => $this->person($order),
                default => $this->reject("Unbekannte Aktion «{$action}»."),
            };
        } catch (ModuleRoleRefused $e) {
            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Organisation, Modul, Konto oder Zuweisung nicht gefunden.');
        }
    }

    private function decide(ModuleRoles $roles, string $action, string $order): int
    {
        $id = $this->uuid($this->argument('id'));
        $row = ModuleAssignment::query()->find($id) ?? RoleSuspension::query()->findOrFail($id);
        if (($action === 'revoke' && ! $row instanceof ModuleAssignment) || ($action === 'resume' && ! $row instanceof RoleSuspension)) {
            return $this->reject($action === 'revoke' ? 'Das ist eine Aussetzung; aufheben mit resume.' : 'Das ist eine Zuweisung; entziehen mit revoke.');
        }
        $by = $this->account('by');
        match ($action) {
            'approve' => $roles->approve($row, $by, $order, (string) $this->operatorId),
            'reject' => $roles->reject($row, $by, $order, (string) $this->operatorId),
            default => $roles->withdraw($row, $by, $order, (string) $this->operatorId),
        };
        $this->audit("module_role.{$action}", $row->organization_id, ['id' => $row->id, 'account_id' => $row->account_id, 'role' => $row->role, 'by' => $by->id, 'order' => $order]);
        $this->info(match ($action) {
            'approve' => 'Bestätigt; gilt sofort.',
            'reject' => 'Antrag abgelehnt.',
            'revoke' => 'Entzogen; gilt sofort.',
            default => 'Aussetzung aufgehoben; gilt mit dem nächsten Token (höchstens 5 Minuten).',
        });

        return self::SUCCESS;
    }

    private function list(string $order): int
    {
        [$organization, $module] = $this->place();
        $account = $this->option('account') === null ? null : $this->account('account');
        $key = ['organization_id' => $organization->id, 'module_id' => $module->id, ...($account === null ? [] : ['account_id' => $account->id])];
        $this->table(['Zuweisung', 'Konto', 'Rolle', 'Zustand', 'Bis und mit', 'Vergeben von', 'Bestätigt von'], ModuleAssignment::query()->where($key)
            ->orderBy('created_at')->get()->map(fn (ModuleAssignment $a): array => [$a->id, $a->account_id, $a->role, $a->state, ModuleRoles::day($a->valid_until), $a->granted_by ?? '–', $a->approved_by ?? '–'])->all());
        $this->table(['Aussetzung', 'Konto', 'Rolle', 'Zustand', 'Bis und mit', 'Grund', 'Ausgesetzt von', 'Bestätigt von'], RoleSuspension::query()->where($key)
            ->orderBy('created_at')->get()->map(fn (RoleSuspension $s): array => [$s->id, $s->account_id, $s->role, $s->state, ModuleRoles::day($s->until), RoleSuspension::REASONS[$s->reason] ?? $s->reason,
                $s->suspended_by ?? '–', $s->approved_by ?? '–'])->all());
        if (! AssignableRoles::enabled()) {
            $this->line('Die Vergabe im Modul ist in dieser Installation abgeschaltet (IDENT_MODULE_ROLES); Aussetzungen gelten trotzdem.');
        }
        $this->audit('module_role.list', $organization->id, ['module' => $module->module_key, 'account_id' => $account?->id, 'order' => $order]);   // zeigt Konto-IDs

        return self::SUCCESS;
    }

    private function acts(string $order): int
    {
        [$organization, $module] = $this->place();
        $rows = DB::table('module_role_acts')->where('organization_id', $organization->id)->where('module_id', $module->id)->whereNull('sighted_at')->orderBy('created_at')->get();
        $this->table(['Zeit (UTC)', 'Schritt', 'Rolle', 'Konto', 'Gehandelt hat'], $rows->map(fn (object $r): array => [$r->created_at, $r->kind, $r->role, $r->account_id ?? '–', $r->actor_id ?? '–'])->all());
        $this->audit('module_role.acts', $organization->id, ['module' => $module->module_key, 'count' => $rows->count(), 'order' => $order]);

        return self::SUCCESS;
    }

    private function sight(ModuleRoles $roles, string $order): int
    {
        [$organization, $module] = $this->place();
        $by = $this->account('by');
        $count = $roles->sight($module, $organization, $by, $order, (string) $this->operatorId);
        $this->audit('module_role.sight', $organization->id, ['module' => $module->module_key, 'by' => $by->id, 'count' => $count, 'order' => $order]);
        $open = DB::table('module_role_acts')->where('organization_id', $organization->id)->where('module_id', $module->id)->whereNull('sighted_at')->count();
        $this->info("{$count} Schritte gesichtet.".($open > 0 ? " {$open} bleiben offen: Sie betreffen die sichtende Person selbst und brauchen eine andere." : ''));

        return self::SUCCESS;
    }

    /** Auskunft an die betroffene Person (VM12, VM15): was gilt, seit wann, bis wann und warum; nur die Angaben dieser Schule, nie eine handelnde Person. */
    private function person(string $order): int
    {
        $organization = Organization::query()->findOrFail($this->uuid($this->option('org')));
        $account = $this->account('account');
        $key = ['account_id' => $account->id, 'organization_id' => $organization->id];
        $this->table(['Schule', 'Modul', 'Rolle', 'Was', 'Zustand', 'Seit', 'Bis und mit', 'Grund'], [
            ...ModuleAssignment::query()->with(['organization', 'module'])->where($key)->orderBy('created_at')->get()
                ->map(fn (ModuleAssignment $a): array => [$a->organization->name, $a->module->module_key, $a->role, 'im Modul vergeben', $a->state, $a->valid_from?->format('Y-m-d') ?? '–', ModuleRoles::day($a->valid_until), '–'])->all(),
            ...RoleSuspension::query()->with(['organization', 'module'])->where($key)->orderBy('created_at')->get()
                ->map(fn (RoleSuspension $s): array => [$s->organization->name, $s->module->module_key, $s->role, 'ausgesetzt', $s->state, $s->since?->format('Y-m-d') ?? '–', ModuleRoles::day($s->until), RoleSuspension::REASONS[$s->reason] ?? $s->reason])->all(),
        ]);
        // Spur für die Fristen (VM22 f; nach einem Wechsel von APP_KEY nicht mehr zuzuordnen, BETRIEB §9d): nur die Zeilen dieser Schule, ohne Rolle und handelnde Person (dort nur Prüfwerte)
        $this->table(['Spur für die Fristen', 'Tag', 'Gelöscht nach'], DB::table('module_role_traces')->where('account_id', $account->id)->where('school', ModulePeople::school($organization->id))
            ->orderBy('noted_on')->get(['kind', 'noted_on'])->map(fn (object $t): array => [$t->kind === 'granted' ? 'Rolle im Modul erhalten' : 'Rolle ausgesetzt', substr((string) $t->noted_on, 0, 10),
                Carbon::parse($t->noted_on)->addMonths(ModulePeople::TRACE_MONTHS)->toDateString()])->all());
        $session = DB::table('module_role_sessions')->where($key)->max('delivered_at');
        $this->line('Letzte Lieferung für die Vergabe im Modul (etwa 15 bis 20 Minuten gespeichert): '.($session === null ? 'keine' : "{$session} UTC").'.');
        $this->audit('module_role.person', $organization->id, ['account_id' => $account->id, 'order' => $order]);

        return self::SUCCESS;
    }

    /** @return array{0: Organization, 1: ConnectedModule} */
    private function place(): array
    {
        return [Organization::query()->findOrFail($this->uuid($this->option('org'))), ConnectedModule::query()->where('module_key', (string) $this->option('module'))->firstOrFail()];
    }

    private function account(string $option): Account
    {
        return Account::query()->findOrFail($this->uuid($this->option($option)));
    }

    /** Nur UUIDs an die Datenbank (PostgreSQL weist anderes mit einem Fehler ab). */
    private function uuid(mixed $value): string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : throw new ModelNotFoundException;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::INVALID;
    }
}
