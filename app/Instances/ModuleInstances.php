<?php

namespace App\Instances;

use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\Organization;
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

    /** Bezeichnung eines Tokens nur technisch, z. B. «2027-01» (Auflage Datenschutz zur Umsetzung, 1). */
    public const LABEL_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,39}$/';

    public function __construct(private readonly ServiceAccounts $accounts) {}

    /**
     * @param  list<string>  $scopes
     * @param  list<Organization>  $organizations
     */
    public function add(OperatorActor $actor, ConnectedModule $module, string $name, array $scopes, array $organizations): ModuleInstance
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Name der Instanz: 2–60 Zeichen, a–z, 0–9 und Bindestrich, beginnt mit einem Buchstaben.');
        }

        return DB::transaction(function () use ($actor, $module, $name, $scopes, $organizations) {
            // Name und Zweck nur technisch, nie Namen von Personen (Auflage Datenschutz 6)
            $account = $this->accounts->create($actor, "instanz {$name}", "Instanz {$name} des Moduls {$module->module_key}", $scopes);
            $instance = ModuleInstance::query()->create(['module_id' => $module->id, 'service_account_id' => $account->id, 'name' => $name]);
            $instance->organizations()->attach(array_map(fn (Organization $o) => $o->id, $organizations));

            return $instance;
        });
    }

    public function assign(OperatorActor $actor, ModuleInstance $instance, Organization $organization): bool
    {
        $changed = $instance->organizations()->syncWithoutDetaching([$organization->id])['attached'] !== [];
        if ($changed) {
            $this->log($actor, $instance, 'instance.assigned', $organization);
        }

        return $changed;
    }

    public function unassign(OperatorActor $actor, ModuleInstance $instance, Organization $organization): bool
    {
        $changed = $instance->organizations()->detach($organization->id) > 0;
        if ($changed) {
            $this->log($actor, $instance, 'instance.unassigned', $organization);
        }

        return $changed;
    }

    /** Zuordnung auch im Audit der Servicekonten (Auflage Datenschutz zur Umsetzung, 2), nur mit IDs. */
    private function log(OperatorActor $actor, ModuleInstance $instance, string $action, Organization $organization): void
    {
        ServiceAccountAudit::query()->create(['service_account_id' => $instance->service_account_id,
            'actor_id' => $actor->getAuthIdentifier(), 'action' => $action,
            'details' => ['organization_id' => $organization->id], 'result' => 'ok']);
    }

    /**
     * Neues Token; mehrere gelten gleichzeitig (Wechsel mit Überlappung). Der Klartext wird nur hier zurückgegeben.
     *
     * @return array{token: ServiceAccountToken, plain: string}
     */
    public function issueToken(OperatorActor $actor, ModuleInstance $instance, string $label, int $days = self::DEFAULT_DAYS): array
    {
        return $this->accounts->createToken($actor, $instance->serviceAccount, $label, $days);
    }

    public function revokeToken(OperatorActor $actor, ServiceAccountToken $token): void
    {
        $this->accounts->revokeToken($actor, $token);
    }

    /** Sperre nur über den Status des Servicekontos (Auflage Datenschutz 3). */
    public function setActive(OperatorActor $actor, ModuleInstance $instance, bool $active): void
    {
        $this->accounts->setStatus($actor, $instance->serviceAccount, $active);
    }

    /**
     * Instanz entfernen: alle Tokens widerrufen, Servicekonto sperren, Instanz und Zuordnungen löschen. Das gesperrte
     * Servicekonto bleibt als Bezug des Audits, bis dessen Frist abgelaufen ist.
     */
    public function remove(OperatorActor $actor, ModuleInstance $instance): void
    {
        DB::transaction(function () use ($actor, $instance) {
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

    /** Audit der Servicekonten nach der Frist löschen (Auflage Datenschutz 4, Vorgabe 365 Tage wie das Sicherheitsprotokoll). */
    public function pruneAudit(int $days): int
    {
        $cutoff = Carbon::now()->subDays(max(30, $days));
        // gesperrte Servicekonten entfernter Instanzen nach derselben Frist mitlöschen (Tokens fallen mit)
        ServiceAccount::query()->where('status', 'disabled')->where('updated_at', '<', $cutoff)
            ->whereNotIn('id', ModuleInstance::query()->select('service_account_id'))->delete();

        return (int) ServiceAccountAudit::query()->where('created_at', '<', $cutoff)->delete();
    }
}
