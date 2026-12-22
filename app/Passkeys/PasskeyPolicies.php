<?php

namespace App\Passkeys;

use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\PasskeyPolicy;
use App\Models\RoleAssignment;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pflicht ein- und ausschalten und Ausnahmen führen (#118; KONZEPT-ANMELDUNG PP7, PP10, PM4, PD5). Nur auf schriftlichen
 * Auftrag, über Befehle. Jeder Schritt steht im Sicherheitsprotokoll; bei Ausnahmen ohne Grund und ohne Auftrag, weil
 * beides auf die Gesundheit schliessen lassen kann.
 */
final class PasskeyPolicies
{
    public const GRACE_DAYS = 30;

    public const EXEMPT_DAYS = 90;

    public function __construct(private readonly PasskeyDuty $duty) {}

    /**
     * Instanzen der Organisation, die nicht durchsetzen (PD5).
     *
     * @return Collection<int, ModuleInstance>
     */
    public function notEnforcing(?Organization $organization): Collection
    {
        return ModuleInstance::query()->with('module')->when($organization !== null, fn ($q) => $q->whereHas('organizations', fn ($q) => $q->whereKey($organization?->id)))
            ->orderBy('name')->get()->filter(fn (ModuleInstance $i): bool => $i->passkey_state !== 'on')->values();
    }

    /**
     * @param  bool  $accepted  die Schule hat bestätigt, dass die Pflicht in Modulen ohne Durchsetzung nicht wirkt
     */
    public function enable(?Organization $organization, int $grace, bool $accepted, string $order, string $operator): PasskeyPolicy
    {
        if (! (bool) config('ident.passkeys.trial_passed', false)) {
            $this->refuse('Die Erprobung mit dem Anmeldedienst (T1, T2, T8) ist nicht als bestanden vermerkt (IDENT_PASSKEY_TRIAL_PASSED, PM7).');
        }
        if ($grace < 7 || $grace > 90) {
            $this->refuse('Die Frist beträgt 7 bis 90 Tage (PP10).');
        }
        $open = $this->notEnforcing($organization);
        if ($open->isNotEmpty() && ! $accepted) {
            $this->refuse('Mindestens eine Instanz setzt die Pflicht nicht durch (status); einschalten nur mit --accept-modules (PD5).');
        }

        return DB::transaction(function () use ($organization, $grace, $open, $order, $operator): PasskeyPolicy {
            $scope = $organization === null ? PasskeyPolicy::PLATFORM : strtolower((string) $organization->id);
            $policy = PasskeyPolicy::query()->where('scope', $scope)->lockForUpdate()->first();
            if ($policy?->active) {
                $this->refuse('Die Pflicht ist schon eingeschaltet.');
            }
            // Frist und Beginn des ersten Einschaltens bleiben, die Frist lässt sich nur verkürzen
            $policy ??= new PasskeyPolicy(['scope' => $scope, 'organization_id' => $organization?->id, 'enabled_at' => Carbon::now(), 'grace_days' => $grace]);
            $policy->forceFill(['active' => true, 'grace_days' => min($policy->grace_days, $grace), 'order_reference' => $order, 'operator' => $operator])->save();
            OperatorLog::record($operator, 'passkey_duty.enabled', $organization === null ? null : $scope, ['scope' => $scope, 'grace_days' => $policy->grace_days,
                'order' => $order, 'not_enforcing' => $open->map(fn (ModuleInstance $i): string => $i->id)->all()]);

            return $policy;
        });
    }

    public function disable(?Organization $organization, string $order, string $operator): void
    {
        DB::transaction(function () use ($organization, $order, $operator): void {
            $scope = $organization === null ? PasskeyPolicy::PLATFORM : strtolower((string) $organization->id);
            $policy = PasskeyPolicy::query()->where('scope', $scope)->where('active', true)->lockForUpdate()->first();
            if ($policy === null) {
                $this->refuse('Die Pflicht ist nicht eingeschaltet.');
            }
            $policy->forceFill(['active' => false, 'order_reference' => $order, 'operator' => $operator])->save();
            OperatorLog::record($operator, 'passkey_duty.disabled', $organization === null ? null : $scope, ['scope' => $scope, 'order' => $order]);
        });
    }

    /** Befristete Ausnahme erteilen oder verlängern (PP7): neuer Entscheid, höchstens 90 Tage ab jetzt. */
    public function exempt(Account $account, int $days, Account $by, string $operator): Carbon
    {
        if ($days < 1 || $days > self::EXEMPT_DAYS) {
            $this->refuse('Eine Ausnahme gilt 1 bis '.self::EXEMPT_DAYS.' Tage (PP7).');
        }
        if ($by->id === $account->id) {
            $this->refuse('Niemand erteilt die Ausnahme für das eigene Konto (PP7).');
        }

        return DB::transaction(function () use ($account, $days, $by, $operator): Carbon {
            Account::query()->whereKey([$account->id, $by->id])->orderBy('id')->lockForUpdate()->get(['id']);
            $organizations = $this->duty->organizationsWithDuty($account);
            if ($organizations === []) {
                $this->refuse('Für dieses Konto ist keine Pflicht eingeschaltet.');
            }
            foreach ($organizations as $organizationId) {
                if (! $this->administers($by, $organizationId)) {
                    $this->refuse('Das erteilende Konto muss in jeder Organisation des Kontos mit Pflicht wirksamer Organisations-Admin sein (PP7).');
                }
            }
            if ($this->duty->privilegedSince($account) !== null) {
                $this->refuse('Für privilegierte Konten gibt es keine Ausnahme (PP7).');
            }
            $until = Carbon::now()->addDays($days);
            $existed = DB::table('passkey_exemptions')->where('account_id', $account->id)->exists();
            DB::table('passkey_exemptions')->updateOrInsert(['account_id' => $account->id],
                ['until' => $until, 'organizations' => json_encode($organizations), 'granted_by' => $by->id, 'operator' => $operator, 'updated_at' => Carbon::now(), ...($existed ? [] : ['created_at' => Carbon::now()])]);
            OperatorLog::record($operator, $existed ? 'passkey_exemption.extended' : 'passkey_exemption.granted', null,
                ['account_id' => $account->id, 'by' => $by->id, 'until' => $until->toIso8601String()]);

            return $until;
        });
    }

    public function endExemption(Account $account, string $operator): bool
    {
        $ended = DB::table('passkey_exemptions')->where('account_id', $account->id)->delete() > 0;
        if ($ended) {
            OperatorLog::record($operator, 'passkey_exemption.ended', null, ['account_id' => $account->id]);
        }

        return $ended;
    }

    /** Abgelaufene Ausnahmen und solche privilegierter Konten löschen; wirkungslos sind sie schon vorher. */
    public function expire(string $operator): int
    {
        $ended = 0;
        foreach (DB::table('passkey_exemptions')->orderBy('account_id')->get(['account_id', 'until']) as $row) {
            $account = Account::query()->whereKey((string) $row->account_id)->first();
            $expired = Carbon::parse($row->until) <= Carbon::now();
            if ($account === null || (! $expired && $this->duty->privilegedSince($account) === null)) {
                continue;
            }
            DB::table('passkey_exemptions')->where('account_id', $row->account_id)->delete();
            OperatorLog::record($operator, 'passkey_exemption.expired', null, ['account_id' => $row->account_id, 'reason' => $expired ? 'expired' : 'privileged']);
            $ended++;
        }

        return $ended;
    }

    /** Rückfallmeldung zur Kenntnis genommen (PD9), im Auftrag einer Person mit Admin-Recht. */
    public function acknowledge(string $alertId, Account $by, string $order, string $operator): void
    {
        DB::transaction(function () use ($alertId, $by, $order, $operator): void {
            $alert = DB::table('passkey_alerts')->where('id', $alertId)->whereNull('done_at')->lockForUpdate()->first();
            if ($alert === null) {
                $this->refuse('Offene Meldung nicht gefunden.');
            }
            if (! $this->administers($by, (string) $alert->organization_id)) {
                $this->refuse('Zur Kenntnis nimmt ein wirksamer Organisations-Admin dieser Organisation (PD9).');
            }
            DB::table('passkey_alerts')->where('id', $alertId)->update(['done_at' => Carbon::now()]);
            OperatorLog::record($operator, 'passkey_alert.acknowledged', (string) $alert->organization_id,
                ['alert_id' => $alertId, 'instance_id' => $alert->instance_id, 'kind' => $alert->kind, 'by' => $by->id, 'order' => $order]);
        });
    }

    /** Konten ohne laufende Funktions- oder Modulrolle: Sie gelten nicht als lernend und fallen unter die Pflicht (PP1). */
    public function withoutRole(Organization $organization): int
    {
        return DB::table('memberships')->where('organization_id', $organization->id)->where('status', 'confirmed')->where('org_role', 'member')
            ->whereNotExists(fn ($q) => $q->from('module_roles')->whereColumn('module_roles.membership_id', 'memberships.id'))
            ->whereNotExists(fn ($q) => $q->from('role_assignments')->whereColumn('role_assignments.account_id', 'memberships.account_id')
                ->whereColumn('role_assignments.organization_id', 'memberships.organization_id')->where('role_assignments.state', RoleAssignment::ACTIVE)
                ->where(fn ($q) => $q->whereNull('role_assignments.valid_until')->orWhere('role_assignments.valid_until', '>', Carbon::now())))
            ->count();
    }

    private function administers(Account $by, string $organizationId): bool
    {
        return DB::table('account_locks')->where('account_id', $by->id)->doesntExist()
            && RoleAssignment::query()->where('organization_id', strtolower($organizationId))->where('account_id', $by->id)->where('function_role', 'org_admin')
                ->where('state', RoleAssignment::ACTIVE)->where('valid_from', '<=', Carbon::now())
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', Carbon::now()))->exists();
    }

    private function refuse(string $detail): never
    {
        throw new ProblemException(422, 'invalid_passkey_duty', $detail);
    }
}
