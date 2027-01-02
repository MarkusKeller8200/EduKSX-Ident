<?php

namespace App\Instances;

use App\Access\AccessProposals;
use App\Access\Transitions;
use App\Access\TransitionTransfers;
use App\Models\ClientBinding;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Modules\UrlGuard;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Instanzen der Module mit Dienst-Token (#91, Bestandsabgleich BA5, BA9): einzige Stelle, die Instanzen anlegt, ihre
 * Organisationen zuordnet und Tokens ausstellt. Tokens, Scopes, Sperre und Audit kommen aus eduksx/core
 * (`ServiceAccounts`, Plattform S2); Handelnde ist immer die Betreiberperson eines Befehls.
 */
final class ModuleInstances
{
    public const NAME_PATTERN = '/^[a-z][a-z0-9-]{1,59}$/';

    public const DEFAULT_DAYS = 90;

    /** Schreibende Scopes: je eine eigene Instanz, Token höchstens 90 Tage gültig (KONZEPT-IDENT IA11, IA12). */
    public const WRITING = [...self::REGISTRY, self::PROPOSALS];

    /** Übergabe lokal geführter Rollen (#159), für jedes Modul. */
    public const PROPOSALS = 'ident:access.proposals';

    /** Nur für die Registry (IA11). */
    private const REGISTRY = ['ident:transitions.report', 'ident:transitions.assign'];

    /** Liest nur, erhält aber ebenfalls nur die Registry, für genau eine Organisation (IA17). */
    public const ORGANIZATIONS = 'ident:transitions.organizations';

    private const WRITING_DAYS = 90;

    /** Bezeichnung eines Tokens nur technisch, z. B. «2027-01» (Auflage Datenschutz zur Umsetzung, 1). */
    public const LABEL_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,39}$/';

    public function __construct(private readonly ServiceAccounts $accounts, private readonly UrlGuard $guard) {}

    /**
     * @param  list<string>  $scopes
     * @param  list<Organization>  $organizations
     */
    public function add(OperatorActor $actor, ConnectedModule $module, string $name, array $scopes, array $organizations): ModuleInstance
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Name der Instanz: 2–60 Zeichen, a–z, 0–9 und Bindestrich, beginnt mit einem Buchstaben.');
        }

        if (array_intersect($scopes, self::WRITING) !== []) {
            if (count(array_unique($scopes)) !== 1) {
                throw new InvalidArgumentException('Ein schreibender Scope steht allein: je Scope eine eigene Instanz (IA11).');
            }
        }
        if ($module->module_key !== Transitions::MODULE && array_intersect($scopes, [...self::REGISTRY, self::ORGANIZATIONS]) !== []) {
            throw new InvalidArgumentException('Diesen Scope erhält nur die Registry (IA11, IA17).');
        }

        return DB::transaction(function () use ($actor, $module, $name, $scopes, $organizations) {
            // das Modul zuerst sperren: gegen einen gleichzeitigen Wechsel der Form
            if (in_array(self::PROPOSALS, $scopes, true) && ! AccountForms::knowsSchool(AccountForms::lock($module->id))) {
                throw new InvalidArgumentException('Dieses Modul führt keine Schule beim Konto: Rollen übergibt es nicht, die Schule vergibt sie in Ident (KONZEPT-ROLLEN UE5).');
            }
            // Name und Zweck nur technisch, nie Namen von Personen (Auflage Datenschutz 6)
            $account = $this->accounts->create($actor, "instanz {$name}", "Instanz {$name} des Moduls {$module->module_key}", $scopes);
            $instance = ModuleInstance::query()->create(['module_id' => $module->id, 'service_account_id' => $account->id, 'name' => $name,
                'account_form' => AccountForms::initial($module->id)]);
            $instance->setRelation('serviceAccount', $account);
            AccountForms::assertOneForm($instance, $instance->account_form, array_map(fn (Organization $o): string => $o->id, $organizations));
            $instance->organizations()->attach(array_map(fn (Organization $o) => $o->id, $organizations), ['created_at' => Carbon::now()]);

            return $instance;
        });
    }

    public function assign(OperatorActor $actor, ModuleInstance $instance, Organization $organization): bool
    {
        $changed = DB::transaction(function () use ($instance, $organization): bool {
            AccountForms::lock($instance->module_id);
            $this->assertFree($instance);
            AccountForms::assertOneForm($instance, $instance->account_form, [$organization->id]);

            return $instance->organizations()->syncWithoutDetaching([$organization->id => ['created_at' => Carbon::now()]])['attached'] !== [];
        });
        if ($changed) {
            $this->log($actor, $instance, 'instance.assigned', $organization);
        }

        return $changed;
    }

    public function unassign(OperatorActor $actor, ModuleInstance $instance, Organization $organization): bool
    {
        $changed = DB::transaction(function () use ($instance, $organization): bool {
            $this->assertFree($instance);

            return $instance->organizations()->detach($organization->id) > 0;
        });
        if ($changed) {
            $this->log($actor, $instance, 'instance.unassigned', $organization);
        }

        return $changed;
    }

    /**
     * Anwendung und Organisation einer fest zugeordneten Instanz ändern sich nur über {@see ClientBindings} (#162, OA2);
     * die Sperre der Zeile hält einen gleichzeitigen Antrag auf.
     */
    private function assertFree(ModuleInstance $instance): void
    {
        ModuleInstance::query()->whereKey($instance->id)->lockForUpdate()->first(['id']);
        $binding = ClientBindings::holding($instance);
        if ($binding !== null) {
            throw new InvalidArgumentException('Die Anwendung dieser Instanz ist fest zugeordnet oder dafür beantragt. Zuerst '
                .($binding->state === ClientBinding::ACTIVE ? 'beenden (ident:binding end' : 'ablehnen (ident:binding reject')." {$binding->id}).");
        }
    }

    /** Zuordnung auch im Audit der Servicekonten (Auflage Datenschutz zur Umsetzung, 2), nur mit IDs. */
    private function log(OperatorActor $actor, ModuleInstance $instance, string $action, Organization $organization): void
    {
        ServiceAccountAudit::query()->create(['service_account_id' => $instance->service_account_id,
            'actor_id' => $actor->getAuthIdentifier(), 'action' => $action, 'organization_id' => strtolower((string) $organization->id),
            'details' => ['organization_id' => $organization->id], 'result' => 'ok']);
    }

    /** Eigene Adresse und eigener OIDC-Client der Instanz (#130, PD4, PD6); leer = wie beim Modul. */
    public function configure(ModuleInstance $instance, ?string $baseUrl, ?string $clientId): void
    {
        if ($baseUrl !== null) {
            $this->guard->check($baseUrl);
        }
        if ($clientId !== null && ConnectedModule::query()->where('oidc_client_id', $clientId)->where('id', '!=', $instance->module_id)->exists()) {
            throw new InvalidArgumentException('Diesen Client führt schon ein anderes Modul.');
        }
        if ($clientId !== null && ModuleInstance::query()->where('oidc_client_id', $clientId)->whereKeyNot($instance->id)->exists()) {
            throw new InvalidArgumentException('Diesen Client führt schon eine andere Instanz.');
        }
        if ($clientId !== null && LoginServiceClients::reserved($clientId)) {
            throw new InvalidArgumentException('Dieser Client gehört zum Anmeldedienst selbst (ident:login-client list).');
        }
        $baseUrl = $baseUrl === null ? null : rtrim($baseUrl, '/');
        // neue Adresse: wieder liefern, bis zwei Lesungen dort keinen Bedarf zeigen (PD7); der letzte Stand bleibt für die Meldung (PD9)
        $reset = $baseUrl === $instance->base_url ? [] : ['passkey_delivers' => true, 'passkey_tried_at' => null,
            'passkey_lowered_at' => null, 'passkey_epoch' => null];
        DB::transaction(function () use ($instance, $baseUrl, $clientId, $reset): void {
            if ($clientId !== $instance->oidc_client_id) {
                $this->assertFree($instance);
            }
            $instance->forceFill(['base_url' => $baseUrl, 'oidc_client_id' => $clientId, ...$reset])->save();
        });
    }

    /**
     * Neues Token; mehrere gelten gleichzeitig (Wechsel mit Überlappung). Der Klartext wird nur hier zurückgegeben.
     *
     * @return array{token: ServiceAccountToken, plain: string}
     */
    public function issueToken(OperatorActor $actor, ModuleInstance $instance, string $label, int $days = self::DEFAULT_DAYS): array
    {
        if ($days > self::WRITING_DAYS && array_intersect($instance->serviceAccount->scopes, self::WRITING) !== []) {
            throw new InvalidArgumentException('Ein Token mit schreibendem Scope gilt höchstens '.self::WRITING_DAYS.' Tage (IA11).');
        }

        return $this->accounts->createToken($actor, $instance->serviceAccount, $label, $days);
    }

    public function revokeToken(OperatorActor $actor, ServiceAccountToken $token): void
    {
        $this->accounts->revokeToken($actor, $token);
        $instanceId = ModuleInstance::query()->where('service_account_id', $token->service_account_id)->value('id');
        if (is_string($instanceId)) {
            TransitionTransfers::dropInstance($instanceId);   // offene Übergaben enden mit dem Token (IA13)
            AccessProposals::dropInstance($instanceId);
        }
    }

    /** Sperre nur über den Status des Servicekontos (Auflage Datenschutz 3). */
    public function setActive(OperatorActor $actor, ModuleInstance $instance, bool $active): void
    {
        $this->accounts->setStatus($actor, $instance->serviceAccount, $active);
        if (! $active) {
            TransitionTransfers::dropInstance($instance->id);
            AccessProposals::dropInstance($instance->id);
        }
    }

    /**
     * Rücksprungadresse der Registry nach der Bestätigung einer Übergabe (#37, UT16): Dorthin schickt Ident die Person, nie an
     * eine Adresse aus der Anfrage.
     */
    public function setReturnUrl(ModuleInstance $instance, ?string $url): void
    {
        if ($url !== null && (strlen($url) > 300 || preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?/[^?\#@\s]*$#D', $url) !== 1)) {
            throw new InvalidArgumentException('Rücksprungadresse: https, mit Pfad, ohne Benutzerteil, Abfrage und Fragment.');
        }
        $instance->forceFill(['return_url' => $url])->save();
    }

    /**
     * Instanz entfernen: alle Tokens widerrufen, Servicekonto sperren, Instanz und Zuordnungen löschen. Das gesperrte
     * Servicekonto bleibt als Bezug des Audits, bis dessen Frist abgelaufen ist.
     */
    public function remove(OperatorActor $actor, ModuleInstance $instance): void
    {
        DB::transaction(function () use ($actor, $instance) {
            $this->assertFree($instance);
            $account = $instance->serviceAccount;
            foreach ($account->tokens()->whereNull('revoked_at')->get() as $token) {
                $this->accounts->revokeToken($actor, $token);
            }
            if ($account->isActive()) {
                $this->accounts->setStatus($actor, $account, false);
            }
            $instance->delete();
        });
    }

    /**
     * Gesperrte Servicekonten entfernter Instanzen nach der Frist löschen, ihre Tokens fallen mit. Das Protokoll der Servicekonten löscht
     * nur der Core, nach festen Fristen und nie unter einem Halt (#243, EduKSX-Core #301; eigene Aktionen: `service_accounts.audit_months`).
     */
    public function pruneAccounts(int $days): int
    {
        $cutoff = Carbon::now()->subDays(max(30, $days));

        return (int) ServiceAccount::query()->where('status', 'disabled')->where('updated_at', '<', $cutoff)
            ->whereNotIn('id', ModuleInstance::query()->select('service_account_id'))->delete();
    }
}
