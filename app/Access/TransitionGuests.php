<?php

namespace App\Access;

use App\Models\Membership;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\CustomRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Personen mit einer Zuweisung im Übertritt, die der aufnehmenden Schule nicht angehören (#37, KONZEPT-IDENT §3d UT12). Die
 * bestätigte, befristete Zuweisung genügt für die Registry dieser Schule; sonst entsteht daraus nichts: keine
 * Zugehörigkeit, kein anderes Modul, keine Wahl der Schule. Hier steht, welche dieser Zuweisungen jetzt tragen:
 *
 * - Rolle im Übertritt, gültig, und die Person hat an der aufnehmenden Schule keine bestätigte Zugehörigkeit,
 * - führt Ident die abgebende Schule, gehört die Person dort noch bestätigt dazu,
 * - Ident führt das Konto an keiner Schule als Lernende oder Erziehungsberechtigte.
 *
 * Die Sperre des Kontos prüft, wer ein Token ausstellt.
 */
final class TransitionGuests
{
    public function __construct(private readonly RoleAssignments $assignments, private readonly OrganizationAccess $access) {}

    /**
     * @param  list<string>|null  $accountIds  nur diese Konten; null = alle der Schule
     * @param  list<string>  $states
     * @return list<RoleAssignment>
     */
    public function of(string $organizationId, ?array $accountIds = null, array $states = [RoleAssignment::ACTIVE]): array
    {
        if (! config('ident.transitions.enabled')) {
            return [];
        }
        $rows = $this->assignments->current($this->outside($organizationId)->whereIn('state', $states), Carbon::now())
            ->when($accountIds !== null, fn (Builder $q) => $q->whereIn('account_id', $accountIds))->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $parents = $this->access->roles($organizationId);
        $excluded = $this->assignments->pupilsOrGuardiansAnywhere(array_values(array_unique($rows->pluck('account_id')->all())));

        return array_values($rows->filter(fn (RoleAssignment $a): bool => ! isset($excluded[$a->account_id])
            && Transitions::isRole(CustomRole::base($a->function_role, $parents) ?? $a->function_role))->all());
    }

    /**
     * Für die Rechteverwaltung der Schule: alle offenen Zuweisungen ohne Zugehörigkeit, auch beantragte, künftige, gesperrte und solche,
     * die zurzeit nicht tragen.
     *
     * @return list<RoleAssignment>
     */
    public function open(string $organizationId): array
    {
        return array_values($this->outside($organizationId)->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', Carbon::now()))
            ->with(['account', 'sendingOrganization'])->orderBy('valid_until')->orderBy('id')->get()->all());
    }

    /**
     * Angehörige dieser Schule mit einer Zuweisung ohne Bindung (UT17): Auch sie läuft nach 90 Tagen ab und lässt sich erneuern.
     *
     * @return list<RoleAssignment>
     */
    public function unboundMembers(string $organizationId): array
    {
        return array_values(RoleAssignment::query()->where('organization_id', strtolower($organizationId))->where('state', RoleAssignment::ACTIVE)->whereNotNull('unbound_confirmed_at')
            ->where('valid_until', '>', Carbon::now())
            ->whereIn('account_id', Membership::query()->where('organization_id', strtolower($organizationId))->where('status', Membership::CONFIRMED)->select('account_id'))
            ->with(['account', 'sendingOrganization'])->orderBy('valid_until')->orderBy('id')->get()->all());
    }

    /**
     * Ohne Zuweisungen im Übertritt an Personen, die der Schule nicht bestätigt angehören: für alles, was die Angehörigen zeigt. Auch wer
     * nur vorgeschlagen oder entzogen ist, trägt dort keine Rolle aus dem Übertritt.
     *
     * @param  Builder<RoleAssignment>  $query  Zuweisungen dieser Schule
     * @return Builder<RoleAssignment>
     */
    public static function without(Builder $query, string $organizationId): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('scopes->transition')
            ->orWhereIn('account_id', Membership::query()->where('organization_id', strtolower($organizationId))->where('status', Membership::CONFIRMED)->select('account_id')));
    }

    /**
     * Ohne Zuweisungen zu einem einzelnen Schulwechsel (UT7): Schon dass es sie gibt, kann auf ein Kind schliessen lassen. Sie sehen nur
     * die Rechteverwaltung der aufnehmenden Schule und die Person selbst.
     *
     * @param  Builder<RoleAssignment>  $query
     * @return Builder<RoleAssignment>
     */
    public static function withoutCases(Builder $query, ?string $exceptAccount = null): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('scopes->transition_case')->when($exceptAccount !== null, fn (Builder $q) => $q->orWhere('account_id', $exceptAccount)));
    }

    /** @return Builder<RoleAssignment> Zuweisungen der Schule an Konten ohne bestätigte Zugehörigkeit */
    private function outside(string $organizationId): Builder
    {
        return RoleAssignment::query()->where('organization_id', strtolower($organizationId))
            ->whereNotIn('account_id', Membership::query()->where('organization_id', strtolower($organizationId))->where('status', Membership::CONFIRMED)->select('account_id'));
    }
}
