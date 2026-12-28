<?php

namespace App\Console\Commands;

use App\Access\AccessConfigurations;
use App\Access\AccessRegister;
use App\Access\AccessRole;
use App\Access\AssignableRoles;
use App\Access\OrganizationAccess;
use App\Access\OrganizationRoles;
use App\Access\RoleAssignments;
use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Organization;
use App\Models\OrganizationRole;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Anpassung durch die Schule (#36 T6), bis die gemeinsame Oberfläche kommt (E55); nur auf schriftlichen Auftrag:
 *
 *     php artisan ident:access-config show --org=<ID> --module=glossary
 *     php artisan ident:access-config draft --org=<ID> --module=glossary --map=pedagogy.teacher=reader,editor \
 *         --map=pedagogy.intern= [--template=pedagogy.teacher] [--accept-update] --requested-by=<Konto-ID> --order=…
 *     php artisan ident:access-config draft --org=<ID> --module=glossary --access=pedagogy.teacher --access-task="…" --access-confirmed \
 *         --requested-by=<Konto-ID> --order=…      (Zugangsrolle, #161; --no-access wählt sie ab)
 *     php artisan ident:access-config draft --org=<ID> --module=registry --assignable=editor --granter=administration.clerk \
 *         --assignable-task="…" --assignable-confirmed --requested-by=<Konto-ID> --order=…   (Vergabe im Modul, #183; --no-assignable nimmt sie zurück)
 *     php artisan ident:access-config validate|submit|reject|publish <Version-ID> --order=…
 *     php artisan ident:access-config approve <Version-ID> --approved-by=<anderes Konto> --order=…
 *     php artisan ident:access-config role-create --org=<ID> --role=org.pedagogy.cycle3_head --parent=pedagogy.teacher \
 *         --name="Stufenleitung Zyklus 3" --requested-by=<Konto-ID> --order=…
 *     php artisan ident:access-config role-rename|role-archive --org=<ID> --role=org.… [--name=…] --order=…
 *     php artisan ident:access-config maintain      (täglich: Ausgangsstände festhalten, Fristen)
 */
final class ManageConfigurations extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:access-config {action : show, draft, validate, submit, approve, reject, publish, role-create, role-rename, role-archive, maintain}
        {configuration? : ID der Version} {--org= : Organisation} {--module= : Modulschlüssel}
        {--map=* : Funktionsrolle=Modulrolle,Modulrolle (leer = keine)} {--template=* : Funktionsrolle zurück auf die Vorlage}
        {--access=* : Funktionsrolle, die die Zugangsrolle des Moduls erhält; ersetzt die bisherige Auswahl (GR3)}
        {--no-access : Zugangsrolle für alle Funktionsrollen abwählen} {--access-task= : Aufgabe der Schule, der das Modul dient (keine Namen)}
        {--access-confirmed : Schule bestätigt: Datenschutzhinweis nennt das Modul, Mitarbeitende informiert, keine der Rollen geht an Lernende}
        {--assignable=* : Rolle des Moduls, die im Modul vergeben werden darf; ersetzt die bisherige Auswahl (VM3)}
        {--granter=* : Funktionsrolle, die im Modul vergeben darf (VM4)} {--no-assignable : Vergabe im Modul zurücknehmen}
        {--assignable-task= : Aufgabe der Schule, der die Vergabe dient (keine Namen)}
        {--assignable-confirmed : Schule bestätigt: Folgenabschätzung, Verzeichnis und Datenschutzhinweis nachgeführt, Mitarbeitende informiert, Vertrag geprüft}
        {--accept-update : wartende Änderungen eines Updates übernehmen (E74)}
        {--role= : eigene Rolle org.<bereich>.<rolle>} {--parent= : Elternrolle} {--name= : Anzeigename der Rolle}
        {--requested-by= : beantragendes Konto} {--approved-by= : genehmigendes Konto}
        {--order= : Referenz des schriftlichen Auftrags der Schule} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Zuordnung der Rollen und eigene Rollen einer Schule führen (nur auf schriftlichen Auftrag)';

    public function handle(AccessConfigurations $configurations, OrganizationAccess $access, OrganizationRoles $roles): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $action = (string) $this->argument('action');
        try {
            if ($action === 'maintain') {
                $this->info("Konfiguration: {$configurations->baselines()} Ausgangsstände festgehalten, {$configurations->purge()} alte Versionen gelöscht.");

                return self::SUCCESS;
            }
            if ($action === 'show') {
                return $this->show($configurations, $access);
            }
            $order = (string) $this->option('order');
            if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
                return $this->reject('--order fehlt: Referenz des schriftlichen Auftrags der Schule (1–100 Zeichen, keine Namen).');
            }

            return str_starts_with($action, 'role-') ? $this->role($roles, $action, $order) : $this->configuration($configurations, $action, $order);
        } catch (ProblemException $e) {
            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Organisation, Modul, Konto, Rolle oder Version nicht gefunden.');
        } catch (QueryException) {
            return $this->reject('Eingabe ungültig (Datenbank hat sie abgewiesen).');   // ohne SQL-Text und Werte
        }
    }

    private function configuration(AccessConfigurations $configurations, string $action, string $order): int
    {
        $operator = (string) $this->operatorId;
        if ($action === 'draft') {
            $changes = [];
            foreach ((array) $this->option('map') as $spec) {
                $parts = explode('=', (string) $spec, 2);
                [$role, $list] = [$parts[0], $parts[1] ?? null];
                if ($list === null || isset($changes[$role])) {
                    return $this->reject('--map als Funktionsrolle=Modulrolle,Modulrolle angeben, je Rolle einmal.');
                }
                $changes[$role] = $list === '' ? [] : array_map(trim(...), explode(',', $list));
            }
            foreach ((array) $this->option('template') as $role) {
                $changes[(string) $role] = null;
            }
            $for = array_values(array_map(strval(...), (array) $this->option('access')));
            if ($for !== [] && $this->option('no-access')) {
                return $this->reject('Entweder --access oder --no-access angeben.');
            }
            $release = $for === [] && ! $this->option('no-access') ? null
                : ['for' => $for, 'task' => (string) $this->option('access-task'), 'confirmed' => (bool) $this->option('access-confirmed')];
            [$roles, $granters] = [array_values(array_map(strval(...), (array) $this->option('assignable'))), array_values(array_map(strval(...), (array) $this->option('granter')))];
            if (($roles !== [] || $granters !== []) && $this->option('no-assignable')) {
                return $this->reject('Entweder --assignable mit --granter oder --no-assignable angeben.');
            }
            $assignable = $roles === [] && $granters === [] && ! $this->option('no-assignable') ? null
                : ['roles' => $roles, 'granters' => $granters, 'task' => (string) $this->option('assignable-task'), 'confirmed' => (bool) $this->option('assignable-confirmed')];
            $configuration = $configurations->draft($this->organization(), $this->module(), $changes, (bool) $this->option('accept-update'),
                $this->account('requested-by'), $order, $operator, $release, $assignable);
        } else {
            $configuration = AccessConfiguration::query()->findOrFail($this->uuid((string) $this->argument('configuration')));
            $impact = match ($action) {
                'validate' => $configurations->validate($configuration, $order, $operator),
                'submit' => $configurations->submit($configuration, $order, $operator),
                'approve' => $configurations->approve($configuration, $this->account('approved-by'), $order, $operator),
                'reject' => $configurations->reject($configuration, $order, $operator),
                'publish' => $configurations->publish($configuration, $order, $operator),
                default => throw new ProblemException(422, 'invalid_configuration', "Unbekannte Aktion «{$action}»."),
            };
            $configuration->refresh();
            $release = $configuration->access_release;
            if ($release !== null && in_array($action, ['submit', 'approve', 'publish'], true)) {
                $this->line("Zugangsrolle «{$release['role']}» für: ".implode(', ', $release['for']).". Aufgabe der Schule: {$release['task']}");
            }
            $assignable = $configuration->assignable_release;
            if ($assignable !== null && in_array($action, ['submit', 'approve', 'publish'], true)) {
                $this->line('Im Modul vergebbar: '.implode(', ', $assignable['roles']).'; vergeben dürfen: '.implode(', ', $assignable['granters']).". Aufgabe der Schule: {$assignable['task']}");
            }
            if (is_array($impact)) {
                $this->table(['Rolle', 'gewinnt', 'verliert'], array_map(fn (string $role, array $change) => [$role, implode(', ', $change['gained']) ?: '–',
                    implode(', ', $change['lost']) ?: '–'], array_keys($impact['roles']), $impact['roles']));
                $this->updates($impact['updates']);
                $this->accessImpact($impact['access'], $configuration);
                foreach (['gained' => 'Neu im Modul vergebbar', 'lost' => 'Nicht mehr im Modul vergebbar (bestehende Vergaben enden)', 'granters_gained' => 'Dürfen neu im Modul vergeben',
                    'granters_lost' => 'Dürfen nicht mehr im Modul vergeben'] as $part => $label) {
                    if ($impact['assignable'][$part] !== []) {
                        $this->warn("{$label}: ".implode(', ', $impact['assignable'][$part]));
                    }
                }
                $this->line($impact['approval'] ? 'Braucht eine zweite Person: submit, dann approve --approved-by=…' : 'Ohne zweite Person veröffentlichbar.');
            }
        }
        $this->audit("access_config.{$action}", $configuration->organization_id, ['configuration_id' => $configuration->id, 'version' => $configuration->version,
            'state' => $configuration->state, 'requested_by' => $configuration->requested_by, 'approved_by' => $configuration->approved_by,
            'access_role_for' => $configuration->access_release['for'] ?? [], 'assignable_roles' => $configuration->assignable_release['roles'] ?? [],
            'granters' => $configuration->assignable_release['granters'] ?? [], 'order' => $order]);
        $this->info("Version {$configuration->version} ({$configuration->id}): {$configuration->state}.");

        return self::SUCCESS;
    }

    private function role(OrganizationRoles $roles, string $action, string $order): int
    {
        $organization = $this->organization();
        $key = (string) $this->option('role');
        $operator = (string) $this->operatorId;
        if ($action === 'role-create') {
            $roles->create($organization, $key, (string) $this->option('parent'), (string) $this->option('name'), $this->account('requested-by'), $order, $operator);
        } else {
            $role = OrganizationRole::query()->where('organization_id', $organization->id)->where('role_key', $key)->firstOrFail();
            match ($action) {
                'role-rename' => $roles->rename($role, (string) $this->option('name'), $order, $operator),
                'role-archive' => $roles->archive($role, $order, $operator),
                default => throw new ProblemException(422, 'invalid_role', "Unbekannte Aktion «{$action}»."),
            };
        }
        $this->audit('access_config.'.str_replace('-', '_', $action), $organization->id, ['role' => $key, 'order' => $order,
            ...($action === 'role-create' ? ['parent' => $this->option('parent'), 'requested_by' => $this->option('requested-by')] : [])]);
        $this->info("Eigene Rolle {$key}: ".match ($action) {
            'role-create' => 'angelegt', 'role-rename' => 'umbenannt', default => 'archiviert',
        }.'.');

        return self::SUCCESS;
    }

    private function show(AccessConfigurations $configurations, OrganizationAccess $access): int
    {
        $organization = $this->organization();
        $module = $this->module();
        $effective = $access->for($module, $organization->id);
        if ($effective === null) {
            return $this->reject('Für dieses Modul ist noch kein Berechtigungsmanifest freigegeben.');
        }
        $this->line('Konfigurationsversion: '.$access->version($module, $organization->id));
        $custom = $access->published($module, $organization->id)->content ?? [];
        $this->table(['Funktionsrolle', 'Modulrollen', 'Zuordnung'], array_map(fn (int|string $role) => [$role, implode(', ', (array) $effective['function_roles'][$role]) ?: '–',
            array_key_exists($role, $custom) ? 'Schule' : 'Vorlage'], array_keys($effective['function_roles'])));
        $manifest = app(AccessRegister::class)->current($module)->access ?? [];
        if (($name = AccessRole::name($manifest)) !== null) {
            $released = AccessRole::released($manifest, $access->published($module, $organization->id), $access->roles($organization->id));
            $this->line("Zugangsrolle «{$name}» (Konto im Modul, keine Rechte): vorgeschlagen für ".(implode(', ', AccessRole::proposed($manifest)) ?: '–')
                .'; von der Schule freigegeben für '.(implode(', ', $released) ?: '– (niemand)'));
        }
        if (($marked = AssignableRoles::marked($manifest)) !== null) {
            $published = $access->published($module, $organization->id);
            $this->line('Im Modul vergebbar (assignable_roles): '.(implode(', ', $marked) ?: '–').'; von der Schule freigegeben: '.(implode(', ', AssignableRoles::released($manifest, $published)) ?: '– (keine)')
                .'; vergeben dürfen: '.(implode(', ', AssignableRoles::granters($manifest, $published)) ?: '– (niemand)').(AssignableRoles::enabled() ? '' : '. Diese Installation hat die Vergabe im Modul abgeschaltet (IDENT_MODULE_ROLES).'));
        }
        $stored = $access->published($module, $organization->id)?->access_release;
        if ($name === null && $stored !== null) {
            $this->line("Zugangsrolle «{$stored['role']}»: von der Schule freigegeben für ".implode(', ', $stored['for']).'; ruht, weil die wirksame Fassung des Moduls sie nicht kennzeichnet (access_role).');
        }
        foreach (OrganizationRole::query()->where('organization_id', $organization->id)->orderBy('role_key')->get() as $role) {
            $this->line("Eigene Rolle {$role->role_key} (von {$role->parent}): {$role->name}".($role->archived_at !== null ? ' – archiviert' : ''));
        }
        $this->updates($configurations->waiting($module, $organization->id));
        foreach (AccessConfiguration::query()->where('organization_id', $organization->id)->where('module_id', $module->id)
            ->whereIn('state', AccessConfiguration::OPEN)->orderBy('version')->get() as $open) {
            $this->line("Offen: Version {$open->version} ({$open->id}), {$open->state}");
        }

        return self::SUCCESS;
    }

    /** @param  array{gained: list<string>, lost: list<string>}  $access */
    private function accessImpact(array $access, AccessConfiguration $configuration): void
    {
        if ($access['gained'] !== []) {
            $this->warn('Zugangsrolle neu für: '.implode(', ', $access['gained']).'. Diese Personen erhalten bei ihrer ersten Anmeldung ein Konto im Modul.');
            $this->line('Aufgabe der Schule: '.($configuration->access_release['task'] ?? '–'));
            $this->line('Bei der Anmeldung erhält das Modul: Vorname, Name und Kennung des Kontos, je nach Anmeldung die E-Mail-Adresse, die Schulen der Person, '
                .'die dieses Modul nutzen, und je Rolle Kennung, Funktionsrolle, Geltungsbereich und Ende der Zuweisung.');
            $this->line('Davon speichern darf es nur Name, Kennung, Zeitpunkte und, wenn sein Steckbrief einen Zweck nennt, die E-Mail-Adresse (GR6).');
        }
        if ($access['lost'] !== []) {
            $this->warn('Zugangsrolle entfällt für: '.implode(', ', $access['lost']).'. Das Modul lässt die Konten ruhen und löscht sie nach seiner Frist (GR8).');
        }
    }

    /** @param  array<string, list<string>>  $updates */
    private function updates(array $updates): void
    {
        foreach ($updates as $group => $items) {
            $label = match ($group) {
                '@template' => 'Vorlage, wartet auf die Schule (Funktionsrolle/Modulrolle)',
                '@parents' => 'Neue Elternrolle, wartet auf die Schule',
                default => "Neue oder geänderte Rechte in «{$group}»",
            };
            $this->warn("Update – {$label}: ".implode(', ', $items));
        }
    }

    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->uuid((string) $this->option('org')));
    }

    private function module(): ConnectedModule
    {
        return ConnectedModule::findByKey((string) $this->option('module')) ?? throw new ModelNotFoundException;
    }

    private function account(string $option): Account
    {
        $value = $this->option($option);

        return Account::query()->findOrFail($this->uuid(is_string($value) ? $value : ''));
    }

    private function uuid(string $value): string
    {
        return Str::isUuid($value) ? strtolower($value) : throw new ModelNotFoundException;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
