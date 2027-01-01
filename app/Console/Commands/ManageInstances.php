<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Instances\AccountForms;
use App\Instances\ClientPermits;
use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Modules\ModuleRejected;
use App\Passkeys\EnforcementStates;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Service\ServiceAccountDenied;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Instanzen der Module mit Dienst-Token (#91, Bestandsabgleich BA5, BA9):
 *
 *     php artisan ident:instance add <name> --module=core --scope=ident:accounts.status --organization=<ID oder Name>
 *     php artisan ident:instance list | show <name>
 *     php artisan ident:instance assign|unassign <name> <organisation>
 *     php artisan ident:instance configure <name> [--url=https://…] [--client=<OIDC-Client>] [--return=https://…]   (#130, #37; leeren mit --url= bzw. --client=)
 *     php artisan ident:instance token <name> [--days=90] [--label=…]   (Klartext nur einmal, nur interaktiv)
 *     php artisan ident:instance revoke-token <token-id>
 *     php artisan ident:instance disable|enable|remove <name>
 *     php artisan ident:instance form <name> --form=account|organization --by=<Konto> --order=<Referenz>   (#169, BA17: beantragen)
 *     php artisan ident:instance approve-form|reject-form <name> --by=<Konto> --order=<Referenz>   (zweite Person)
 *     php artisan ident:instance prune-audit                            (täglich: Servicekonten entfernter Instanzen nach 365 Tagen löschen, alte Anträge schliessen)
 *
 * Ändernde Aktionen verlangen das Kürzel der Betreiberperson (#77) und stehen im Sicherheitsprotokoll und im Audit
 * der Servicekonten. Namen und Bezeichnungen nur technisch, keine Namen von Personen.
 */
final class ManageInstances extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:instance {action : add, list, show, assign, unassign, configure, token, revoke-token, disable, enable, remove, form, approve-form, reject-form, prune-audit}
        {instance? : Name der Instanz bzw. ID des Tokens (revoke-token)}
        {organization? : ID oder Name der Organisation (assign, unassign)}
        {--module= : Modulschlüssel (add)}
        {--scope=* : Scope des Dienst-Tokens (add), z. B. ident:accounts.status}
        {--organization=* : Organisation der Instanz (add), ID oder Name}
        {--url= : eigene Adresse der Instanz (configure)} {--client= : eigener OIDC-Client der Instanz (configure)}
        {--return= : Rücksprungadresse der Registry nach der Bestätigung einer Übergabe (configure, nur Scope ident:transitions.assign)}
        {--days=90 : Gültigkeit des Tokens in Tagen (token, höchstens 365)}
        {--label= : technische Bezeichnung des Tokens (token), z. B. «2027-01»; keine Namen von Personen}
        {--form= : Form des Bestandsabgleichs (form): account oder organization} {--stores-organization : Das Modul speichert die Schule beim Konto (form --form=organization)}
        {--by= : Konto der handelnden Person (form, approve-form)} {--order= : Referenz des Auftrags (form, approve-form, reject-form)}
        {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Instanzen der Module: Dienst-Tokens und zugeordnete Organisationen verwalten';

    public function handle(ModuleInstances $instances): int
    {
        $action = (string) $this->argument('action');
        if (in_array($action, ['list', 'show'], true)) {
            return $action === 'list' ? $this->listInstances() : $this->show();
        }
        if ($action === 'prune-audit') {
            $this->line($instances->pruneAccounts((int) config('ident.instances.audit_retention_days', 365)).' Servicekonto/Servicekonten entfernter Instanzen gelöscht.');
            $this->line(app(AccountForms::class)->expire('planer').' Antrag/Anträge zur Form verfallen.');
            app(ClientPermits::class)->expire();

            return self::SUCCESS;
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $actor = new OperatorActor((string) $this->operatorId);
        try {
            return match ($action) {
                'add' => $this->add($instances, $actor),
                'assign', 'unassign' => $this->assignment($instances, $actor, $action === 'assign'),
                'configure' => $this->configureInstance($instances),
                'token' => $this->token($instances, $actor),
                'revoke-token' => $this->revoke($instances, $actor),
                'disable', 'enable' => $this->status($instances, $actor, $action === 'enable'),
                'remove' => $this->remove($instances, $actor),
                'form', 'approve-form', 'reject-form' => $this->form($action),
                default => $this->reject('Unbekannte Aktion «'.$action.'».'),
            };
        } catch (ServiceAccountDenied|InvalidArgumentException|ModuleRejected|ProblemException $e) {
            return $this->reject($e->getMessage());
        }
    }

    private function add(ModuleInstances $instances, OperatorActor $actor): int
    {
        $name = (string) $this->argument('instance');
        $module = ConnectedModule::query()->where('module_key', (string) $this->option('module'))->first();
        if ($module === null) {
            return $this->reject('Modul fehlt oder ist nicht im Modulverzeichnis: --module=<schlüssel>.');
        }
        $scopes = array_values(array_filter((array) $this->option('scope'), 'is_string'));
        if ($scopes === []) {
            return $this->reject('Mindestens ein Scope nötig: --scope=ident:accounts.status.');
        }
        $organizations = [];
        foreach ((array) $this->option('organization') as $ref) {
            $org = $this->organization((string) $ref);
            if ($org === null) {
                return $this->reject("Organisation «{$ref}» nicht gefunden.");
            }
            $organizations[] = $org;
        }
        if (ModuleInstance::query()->where('name', $name)->exists()) {
            return $this->reject("Instanz «{$name}» gibt es schon.");
        }
        $instance = $instances->add($actor, $module, $name, $scopes, $organizations);
        $this->audit('instance.added', null, ['instance_id' => $instance->id, 'module' => $module->module_key,
            'scopes' => $scopes, 'organizations' => array_map(fn (Organization $o) => $o->id, $organizations)]);
        $this->readEnforcement($instance);
        $this->info("Instanz «{$name}» angelegt. Token: php artisan ident:instance token {$name}");

        return self::SUCCESS;
    }

    private function assignment(ModuleInstances $instances, OperatorActor $actor, bool $assign): int
    {
        $instance = $this->instance();
        $org = $this->organization((string) $this->argument('organization'));
        if ($instance === null || $org === null) {
            return $this->reject('Instanz oder Organisation nicht gefunden.');
        }
        $changed = $assign ? $instances->assign($actor, $instance, $org) : $instances->unassign($actor, $instance, $org);
        if ($changed) {
            $this->audit($assign ? 'instance.assigned' : 'instance.unassigned', $org->id, ['instance_id' => $instance->id]);
            if ($assign) {
                $this->readEnforcement($instance);
            }
        }
        $this->info($changed ? 'Zuordnung geändert.' : 'Nichts zu ändern.');

        return self::SUCCESS;
    }

    /** Stand der Passkey-Durchsetzung beim Eintragen lesen (PD4); nicht lesbar: der Lauf alle 15 Minuten holt es nach. */
    private function readEnforcement(ModuleInstance $instance): bool
    {
        $states = app(EnforcementStates::class);
        $read = $states->read($instance);
        if ($read) {
            $states->reportNew($instance);
        }

        return $read;
    }

    private function configureInstance(ModuleInstances $instances): int
    {
        $instance = $this->instance();
        if ($instance === null) {
            return $this->reject('Instanz nicht gefunden.');
        }
        // nicht angegeben: unverändert; leer (--url=): wieder wie beim Modul
        $value = fn (mixed $given, ?string $current): ?string => ! is_string($given) ? $current : (trim($given) === '' ? null : trim($given));
        $url = $value($this->option('url'), $instance->base_url);
        $client = $value($this->option('client'), $instance->oidc_client_id);
        $return = $value($this->option('return'), $instance->return_url);
        if ($return !== $instance->return_url) {
            if ($return !== null && ! in_array('ident:transitions.assign', $instance->serviceAccount->scopes, true)) {
                return $this->reject('Eine Rücksprungadresse braucht nur die Instanz mit dem Scope ident:transitions.assign.');
            }
            $instances->setReturnUrl($instance, $return);
        }
        $instances->configure($instance, $url, $client);
        $this->audit('instance.configured', null, ['instance_id' => $instance->id, 'own_url' => $url !== null, 'own_client' => $client !== null, 'return_url' => $return !== null]);
        $read = $this->readEnforcement($instance);
        $this->info('Instanz geändert. Durchsetzung der Passkey-Pflicht: '.($read ? EnforcementStates::describe($instance) : 'Steckbrief nicht lesbar').'.');

        return self::SUCCESS;
    }

    private function token(ModuleInstances $instances, OperatorActor $actor): int
    {
        // Klartext nur am Terminal, nie in Protokollen, Zeitplan oder CI (Auflage Datenschutz 5)
        if (! $this->input->isInteractive()) {
            return $this->reject('Ein Token wird nur interaktiv ausgegeben (ohne --no-interaction).');
        }
        $instance = $this->instance();
        if ($instance === null) {
            return $this->reject('Instanz nicht gefunden.');
        }
        $label = (string) ($this->option('label') ?: now()->format('Y-m-d'));
        if (preg_match(ModuleInstances::LABEL_PATTERN, $label) !== 1) {
            return $this->reject('Bezeichnung nur technisch: a–z, 0–9, Punkt, Bindestrich, Unterstrich, höchstens 40 Zeichen.');
        }
        ['token' => $token, 'plain' => $plain] = $instances->issueToken($actor, $instance, $label, (int) $this->option('days'));
        $this->audit('instance.token_issued', null, ['instance_id' => $instance->id, 'token_id' => $token->id,
            'expires_at' => $token->expires_at->toIso8601String()]);
        $this->warn('Token sofort als Geheimnis beim Modul ablegen; es wird nicht noch einmal angezeigt. Keine Kopie aufbewahren.');
        $this->line($plain);

        return self::SUCCESS;
    }

    private function revoke(ModuleInstances $instances, OperatorActor $actor): int
    {
        $id = (string) $this->argument('instance');
        $token = Str::isUuid($id) ? ServiceAccountToken::query()->find($id) : null;
        $instance = $token === null ? null : ModuleInstance::query()->where('service_account_id', $token->service_account_id)->first();
        if ($token === null || $instance === null) {
            return $this->reject('Token einer Instanz nicht gefunden.');
        }
        $instances->revokeToken($actor, $token);
        $this->audit('instance.token_revoked', null, ['instance_id' => $instance->id, 'token_id' => $token->id]);
        $this->info('Token widerrufen.');

        return self::SUCCESS;
    }

    private function status(ModuleInstances $instances, OperatorActor $actor, bool $active): int
    {
        $instance = $this->instance();
        if ($instance === null) {
            return $this->reject('Instanz nicht gefunden.');
        }
        $instances->setActive($actor, $instance, $active);
        $this->audit($active ? 'instance.enabled' : 'instance.disabled', null, ['instance_id' => $instance->id]);
        $this->info($active ? 'Instanz freigegeben.' : 'Instanz gesperrt; alle Tokens sind ab sofort ungültig.');

        return self::SUCCESS;
    }

    private function remove(ModuleInstances $instances, OperatorActor $actor): int
    {
        $instance = $this->instance();
        if ($instance === null) {
            return $this->reject('Instanz nicht gefunden.');
        }
        if (! $this->confirm("Instanz «{$instance->name}» entfernen und alle Tokens widerrufen?")) {
            return self::FAILURE;
        }
        $id = $instance->id;
        $instances->remove($actor, $instance);
        $this->audit('instance.removed', null, ['instance_id' => $id]);
        $this->info('Instanz entfernt.');

        return self::SUCCESS;
    }

    /** Form des Bestandsabgleichs (#169): Antrag und Bestätigung durch zwei Personen, auf Auftrag. */
    private function form(string $action): int
    {
        $instance = $this->instance();
        $order = (string) $this->option('order');
        if ($instance === null) {
            return $this->reject('Instanz nicht gefunden.');
        }
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt oder ist ungültig: Referenz (1–100 Zeichen, keine Namen).');
        }
        $id = $this->option('by');
        $by = is_string($id) && Str::isUuid($id) ? Account::query()->find($id) : null;
        if ($by === null && $action !== 'reject-form') {
            return $this->reject('Konto nicht gefunden: --by=<ID>.');
        }
        $forms = app(AccountForms::class);
        $details = ['instance_id' => $instance->id, 'by' => $by?->id, 'order' => $order];
        $event = 'instance.'.['form' => 'form_requested', 'approve-form' => 'form_approved', 'reject-form' => 'form_rejected'][$action];
        $requested = $action === 'form' ? $this->option('form') : $instance->form_request;
        $details['form'] = in_array($requested, [ModuleInstance::FORM_ACCOUNT, ModuleInstance::FORM_ORGANIZATION], true) ? $requested : null;
        // Antrag auf «mit Organisation» gibt es nur mit dieser Erklärung (BA17); sie steht auch bei der Bestätigung
        $details['stores_organization'] = $requested === ModuleInstance::FORM_ORGANIZATION && ($action !== 'form' || (bool) $this->option('stores-organization'));
        try {
            $result = match (true) {
                $by === null || $action === 'reject-form' => $forms->reject($instance),
                $action === 'form' => $forms->request($instance, (string) $requested, (bool) $this->option('stores-organization'), $by, (string) $this->operatorId),
                default => $forms->approve($instance, $by, (string) $this->operatorId),
            };
        } catch (ProblemException $e) {
            $this->audit($event, null, [...$details, 'result' => 'denied']);

            throw $e;
        }
        $this->audit($event, null, $details);
        if ($action === 'approve-form' && $details['stores_organization']) {
            $this->warn('Bestätigt ist damit auch: Das Modul speichert die Schule beim Konto (BA17). Trifft das nicht zu, die Form sofort zurückstellen.');
        }
        $this->info('Bestandsabgleich dieser Instanz: '.self::formLabel($result->account_form).'.'
            .($result->form_request === null ? '' : ' Beantragt: '.self::formLabel($result->form_request).($result->form_request === ModuleInstance::FORM_ORGANIZATION ? ' (Erklärung: Das Modul speichert die Schule beim Konto)' : '').'; wartet auf die zweite Person (approve-form, anderes Konto und anderes Kürzel).'));

        return self::SUCCESS;
    }

    private static function formLabel(string $form): string
    {
        return $form === ModuleInstance::FORM_ACCOUNT ? 'je Konto ohne Organisation' : 'mit Organisation';
    }

    private function listInstances(): int
    {
        $rows = ModuleInstance::query()->with(['module', 'serviceAccount'])->withCount('organizations')->orderBy('name')->get()
            ->map(fn (ModuleInstance $i) => [$i->name, $i->module->module_key, $i->serviceAccount->status,
                implode(', ', $i->serviceAccount->scopes), (int) $i->getAttribute('organizations_count'),
                self::formLabel($i->account_form).($i->form_request === null ? '' : ' (Antrag offen)')])->all();
        $this->table(['Instanz', 'Modul', 'Status', 'Scopes', 'Organisationen', 'Bestandsabgleich'], $rows);

        return self::SUCCESS;
    }

    private function show(): int
    {
        $instance = $this->instance();
        if ($instance === null) {
            return $this->reject('Instanz nicht gefunden.');
        }
        $this->table(['Organisation', 'Name'], $instance->organizations()->orderBy('name')->get()
            ->map(fn (Organization $o) => [$o->id, $o->name])->all());
        $this->table(['Token', 'Bezeichnung', 'Läuft ab', 'Zuletzt genutzt', 'Widerrufen'], $instance->serviceAccount->tokens()
            ->orderBy('created_at')->get()->map(fn (ServiceAccountToken $t) => [$t->id, $t->name, $t->expires_at->toIso8601String(),
                $t->last_used_at?->toIso8601String() ?? '–', $t->revoked_at?->toIso8601String() ?? '–'])->all());

        return self::SUCCESS;
    }

    private function instance(): ?ModuleInstance
    {
        return ModuleInstance::query()->with('serviceAccount')->where('name', (string) $this->argument('instance'))->first();
    }

    private function organization(string $ref): ?Organization
    {
        return Str::isUuid($ref)
            ? Organization::query()->find($ref)
            : Organization::query()->where('name', $ref)->first();
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
