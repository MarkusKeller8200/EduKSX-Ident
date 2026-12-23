<?php

namespace App\Instances;

use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\ClientBinding;
use App\Models\ClientPermit;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\Organization;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Feste Organisation einer Anwendung (#162; KONZEPT-ANMELDUNG §4b OA2): einzige Stelle, die Zuordnungen ändert.
 *
 * - Antrag und Bestätigung durch eine zweite Person (anderes Konto, anderes Betreiberkürzel), mit Auftrag.
 * - Eine einmal zugeordnete Anwendung dient nie einer anderen Organisation und keinem anderen Modul, auch nicht nach dem
 *   Ende: Dafür braucht es eine neue Anwendung mit eigenem Geheimnis.
 * - Beenden darf eine einzelne Person sofort; die Anwendung erhält danach kein Token, bis dieselbe Organisation neu
 *   bestätigt ist. Sie fällt nie auf das Verhalten ohne Zuordnung zurück.
 */
final class ClientBindings
{
    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    /** Massgebender Eintrag einer Anwendung: der aktive, sonst der letzte beendete (sperrt). Anträge zählen nicht. */
    public static function forClient(string $clientId): ?ClientBinding
    {
        return ClientBinding::query()->with('module')->where('client_id', $clientId)->whereIn('state', [ClientBinding::ACTIVE, ClientBinding::ENDED])
            ->orderByRaw("case when state = 'active' then 0 else 1 end")->orderByDesc('ended_at')->first();
    }

    /** Hält ein laufender Antrag oder eine aktive Zuordnung diese Instanz fest? */
    public static function holding(ModuleInstance $instance): ?ClientBinding
    {
        return ClientBinding::query()->where('instance_id', $instance->id)->whereIn('state', [ClientBinding::REQUESTED, ClientBinding::ACTIVE])->first();
    }

    public function request(ModuleInstance $instance, Account $by, string $order, string $operator): ClientBinding
    {
        try {
            return DB::transaction(function () use ($instance, $by, $order, $operator): ClientBinding {
                ActingAccount::assert($by, 'invalid_client_binding');
                $current = $this->lock($instance->id);
                $organization = $this->organizationOf($current);
                if (ClientBinding::query()->where('client_id', $current->oidc_client_id)->where('state', ClientBinding::ACTIVE)->exists()) {
                    $this->refuse('Diese Anwendung ist schon zugeordnet.');
                }

                return ClientBinding::query()->create(['client_id' => $current->oidc_client_id, 'instance_id' => $current->id, 'module_id' => $current->module_id,
                    'organization_id' => $organization->id, 'bound_organization' => $organization->id, 'state' => ClientBinding::REQUESTED,
                    'requested_by' => $by->id, 'requested_operator' => $operator, 'order_reference' => $order, 'operator' => $operator]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->refuse('Für diese Anwendung ist schon ein Antrag offen.');
        }
    }

    public function approve(ClientBinding $binding, Account $by, string $order, string $operator): ClientBinding
    {
        return $this->change($binding, [ClientBinding::REQUESTED], function (ClientBinding $b) use ($by, $order, $operator): void {
            ActingAccount::assert($by, 'invalid_client_binding');
            if ($b->requested_by === null) {
                $this->refuse('Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).');
            }
            if ($by->id === $b->requested_by || OperatorLog::same($operator, $b->requested_operator)) {
                $this->refuse('Bestätigen muss eine zweite Person mit eigenem Konto und eigenem Kürzel (OA2).');
            }
            $instance = $b->instance_id === null ? null : $this->lock($b->instance_id);
            if ($instance === null || $instance->oidc_client_id !== $b->client_id || $this->organizationOf($instance)->id !== $b->organization_id) {
                $this->refuse('Die Instanz passt nicht mehr zum Antrag; bitte ablehnen und neu beantragen.');
            }
            // «nur Anmeldung» und feste Organisation schliessen sich aus; die E-Mail-Adresse braucht dann die Zustimmung der Schule (#170, FA8)
            foreach (ClientPermit::query()->where('client_id', $b->client_id)->get() as $permit) {
                $permit->delete();
                OperatorLog::record($operator, 'client_permit.withdrawn', null, ['client_id' => $b->client_id, 'kind' => $permit->kind, 'order' => $order, 'reason' => 'binding']);
            }
            $b->forceFill(['state' => ClientBinding::ACTIVE, 'approved_by' => $by->id, 'decided_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    public function reject(ClientBinding $binding, string $order, string $operator): ClientBinding
    {
        return $this->close($binding, ClientBinding::REQUESTED, ClientBinding::REJECTED, $order, $operator);
    }

    /** Sofort anhalten: Die Anwendung erhält kein Token mehr, auch nicht bei der Erneuerung. */
    public function end(ClientBinding $binding, string $order, string $operator): ClientBinding
    {
        return $this->close($binding, ClientBinding::ACTIVE, ClientBinding::ENDED, $order, $operator);
    }

    /**
     * Täglicher Lauf: verfallene Anträge ablehnen; nach der Frist abgelehnte und abgelöste Einträge löschen. Der letzte
     * beendete Eintrag einer Anwendung bleibt, sonst würde sie frei; er verliert alle Angaben zu Personen und Auftrag.
     *
     * @return array{expired: int, deleted: int, reduced: int, requests: int}
     */
    public function maintain(string $operator): array
    {
        $now = Carbon::now();
        $expired = 0;
        foreach (ClientBinding::query()->where('state', ClientBinding::REQUESTED)->where('created_at', '<', $now->copy()->subDays(self::REQUEST_DAYS))->orderBy('id')->get() as $binding) {
            try {
                $this->reject($binding, 'request-expired', $operator);
            } catch (ProblemException) {
                continue;   // inzwischen entschieden
            }
            OperatorLog::record($operator, 'client_binding.expired', $binding->organization_id, ['binding_id' => $binding->id]);
            $expired++;
        }
        $limit = $now->copy()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));
        $deleted = 0;
        $reduced = 0;
        foreach (ClientBinding::query()->whereIn('state', [ClientBinding::ENDED, ClientBinding::REJECTED])->where('ended_at', '<', $limit)->orderBy('id')->get() as $old) {
            $deciding = $old->state === ClientBinding::ENDED && self::forClient($old->client_id)?->id === $old->id;
            if (! $deciding) {
                $old->delete();
                $deleted++;
            } elseif ($old->operator !== null) {
                $old->forceFill(['requested_by' => null, 'requested_operator' => null, 'approved_by' => null, 'order_reference' => null, 'operator' => null])->save();
                $reduced++;
            }
        }

        return ['expired' => $expired, 'deleted' => $deleted, 'reduced' => $reduced,
            'requests' => ClientBinding::query()->where('state', ClientBinding::REQUESTED)->count()];
    }

    private function close(ClientBinding $binding, string $from, string $to, string $order, string $operator): ClientBinding
    {
        return $this->change($binding, [$from], fn (ClientBinding $b) => $b->forceFill(['state' => $to, 'ended_at' => Carbon::now(),
            'order_reference' => $order, 'operator' => $operator])->save());
    }

    /**
     * @param  list<string>  $states
     * @param  callable(ClientBinding): mixed  $step
     */
    private function change(ClientBinding $binding, array $states, callable $step): ClientBinding
    {
        return DB::transaction(function () use ($binding, $states, $step): ClientBinding {
            // Instanz zuerst, wie beim Antrag und in ModuleInstances: eine Reihenfolge der Sperren
            if ($binding->instance_id !== null) {
                ModuleInstance::query()->whereKey($binding->instance_id)->lockForUpdate()->first(['id']);
            }
            $b = ClientBinding::query()->lockForUpdate()->findOrFail($binding->id);
            if (! in_array($b->state, $states, true)) {
                $this->refuse("Im Zustand «{$b->state}» geht das nicht.");
            }
            $step($b);

            return $b;
        });
    }

    private function lock(string $instanceId): ModuleInstance
    {
        return ModuleInstance::query()->lockForUpdate()->find($instanceId) ?? $this->refuse('Die Instanz gibt es nicht mehr.');
    }

    /** Die eine Organisation der Instanz, wenn sie eine eigene Anwendung hat und diese frei oder früher gleich zugeordnet war. */
    private function organizationOf(ModuleInstance $instance): Organization
    {
        $client = $instance->oidc_client_id;
        if ($client === null || ConnectedModule::query()->where('oidc_client_id', $client)->exists()) {
            $this->refuse('Die Instanz braucht eine eigene Anwendung, die kein Modul verwendet (ident:instance configure --client=…).');
        }
        $organizations = $instance->organizations()->get();
        $organization = $organizations->first();
        if ($organization === null || $organizations->count() !== 1) {
            $this->refuse('Die Instanz muss genau einer Organisation zugeordnet sein (ident:instance assign, unassign).');
        }
        $before = self::forClient($client);
        if ($before !== null && ($before->bound_organization !== $organization->id || $before->module_id !== $instance->module_id)) {
            $this->refuse('Diese Anwendung gehörte schon zu einer anderen Organisation oder einem anderen Modul. Bitte eine neue Anwendung mit eigenem Geheimnis anlegen (OA2).');
        }

        return $organization;
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_client_binding', $message);
    }
}
