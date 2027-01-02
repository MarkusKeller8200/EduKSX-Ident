<?php

namespace App\Console\Commands;

use App\Access\AccessProposals;
use App\Access\RoleAssignments;
use App\Instances\AccountForms;
use App\Models\AccessProposal;
use App\Models\ConnectedModule;
use App\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lokal geführte Rollen eines Moduls als Vorschläge (#159, KONZEPT-ROLLEN §8n UE13): je Schule und Modul einschalten, auf
 * schriftlichen Auftrag der Schule. Der Betrieb sieht nur Zahlen (UE10); entschieden wird im Schulportal.
 *
 *     php artisan ident:proposals enable --org=<ID> --module=glossary --order=SCH-2027-3
 *     php artisan ident:proposals disable --org=<ID> --module=glossary --order=SCH-2027-4     (offene Vorschläge fallen weg)
 *     php artisan ident:proposals list
 */
final class ManageProposals extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:proposals {action : enable, disable, list}
        {--org= : Organisation} {--module= : Modul} {--order= : Referenz des schriftlichen Auftrags der Schule} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Vorschläge aus Modulen je Schule und Modul ein- und ausschalten';

    public function handle(): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }

        return match ((string) $this->argument('action')) {
            'enable' => $this->change(true),
            'disable' => $this->change(false),
            'list' => $this->list(),
            default => $this->reject('Unbekannte Aktion.'),
        };
    }

    private function change(bool $enable): int
    {
        $order = (string) $this->option('order');
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt: Referenz des schriftlichen Auftrags (1–100 Zeichen, keine Namen).');
        }
        $id = (string) $this->option('org');
        $organization = Str::isUuid($id) ? Organization::query()->find(strtolower($id)) : null;
        $module = ConnectedModule::query()->where('module_key', (string) $this->option('module'))->first();
        if ($organization === null || $module === null) {
            return $this->reject('Organisation oder Modul nicht gefunden.');
        }
        if ($enable && ! AccountForms::knowsSchool($module)) {
            return $this->reject('Dieses Modul führt keine Schule beim Konto: Rollen übergibt es nicht, die Schule vergibt sie in Ident (KONZEPT-ROLLEN UE5).');
        }
        if ($enable) {
            $key = ['organization_id' => $organization->id, 'module_id' => $module->id];
            DB::table('access_proposal_openings')->insertOrIgnore(['id' => (string) Str::uuid7(), 'organization_id' => $organization->id, 'module_id' => $module->id,
                'order_reference' => $order, 'operator' => (string) $this->operatorId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('access_proposal_openings')->where($key)->update(['order_reference' => $order, 'operator' => (string) $this->operatorId, 'updated_at' => now()]);   // schon eingeschaltet: Es zählt der neue Auftrag
        } else {
            AccessProposals::shut((string) $organization->id, (string) $module->id);
        }
        $this->audit($enable ? 'proposal.opened' : 'proposal.shut', (string) $organization->id, ['module' => $module->module_key, 'order' => $order]);
        $this->info($enable ? 'Eingeschaltet.' : 'Ausgeschaltet. Offene Vorschläge und Übergaben sind gelöscht.');
        if ($enable && ! AccessProposals::open($module, $organization)) {
            $this->warn('Wirkt erst mit IDENT_ACCESS_PROPOSALS=true und freigeschaltetem Portal der Schule.');
        }

        return self::SUCCESS;
    }

    private function list(): int
    {
        $rows = DB::table('access_proposal_openings as o')->join('organizations', 'organizations.id', '=', 'o.organization_id')->join('modules', 'modules.id', '=', 'o.module_id')
            ->orderBy('organizations.name')->orderBy('modules.module_key')->get(['o.organization_id', 'o.module_id', 'organizations.name', 'modules.module_key', 'o.order_reference']);
        $this->table(['Schule', 'Modul', 'Auftrag', 'Offene Vorschläge'], $rows->map(fn (object $row): array => [$row->name, $row->module_key, $row->order_reference,
            AccessProposal::pending()->where('organization_id', $row->organization_id)->where('module_id', $row->module_id)->count()])->all());

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
