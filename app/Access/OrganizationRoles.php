<?php

namespace App\Access;

use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Eigene Rollen einer Schule anlegen, umbenennen und archivieren (#36 T6; R4, R20, R24, S10). Regeln aus dem Core
 * ({@see CustomRole}). Eine eigene Rolle gibt für sich keine Rechte: Sie erbt die vererbbaren Rechte ihrer Elternkette,
 * weitere erhält sie nur über eine veröffentlichte Zuordnung ({@see AccessConfigurations}).
 */
final class OrganizationRoles
{
    public function __construct(private readonly OrganizationAccess $access) {}

    public function create(Organization $organization, string $key, string $parent, string $name, Account $requestedBy, string $order, string $operator): OrganizationRole
    {
        if (! Membership::query()->where('account_id', $requestedBy->id)->where('organization_id', $organization->id)->where('status', Membership::CONFIRMED)->exists()) {
            $this->refuse('Das beantragende Konto hat keine bestätigte Zugehörigkeit zu dieser Organisation (I14).');
        }

        return DB::transaction(function () use ($organization, $key, $parent, $name, $requestedBy, $order, $operator) {
            $this->hold($organization->id);
            $problems = CustomRole::problems($key, $parent, $name, $this->access->roles($organization->id));
            if ($problems === [] && OrganizationRole::query()->where('organization_id', $organization->id)->where('role_key', $key)->exists()) {
                $problems[] = 'Diesen Schlüssel gibt es schon oder gab es schon; er wird nie neu vergeben (R24).';
            }
            if ($problems !== []) {
                $this->refuse(implode(' ', $problems));
            }

            return OrganizationRole::query()->create(['organization_id' => $organization->id, 'role_key' => $key, 'parent' => $parent, 'name' => $name,
                'requested_by' => $requestedBy->id, 'order_reference' => $order, 'operator' => $operator]);
        });
    }

    public function rename(OrganizationRole $role, string $name, string $order, string $operator): void
    {
        if ($role->archived_at !== null) {
            $this->refuse('Die Rolle ist archiviert.');
        }
        $parents = $this->access->roles($role->organization_id);
        unset($parents[$role->role_key]);
        $problems = CustomRole::problems($role->role_key, $role->parent, $name, $parents);
        if ($problems !== []) {
            $this->refuse(implode(' ', $problems));
        }
        $role->forceFill(['name' => $name, 'order_reference' => $order, 'operator' => $operator])->save();
    }

    /** Archivieren, nur wenn nichts mehr an der Rolle hängt (R24). */
    public function archive(OrganizationRole $role, string $order, string $operator): void
    {
        DB::transaction(function () use ($role, $order, $operator): void {
            $this->hold($role->organization_id);
            $role->refresh();
            if ($role->archived_at !== null) {
                $this->refuse('Die Rolle ist schon archiviert.');
            }
            $now = Carbon::now();
            $assigned = RoleAssignment::query()->where('organization_id', $role->organization_id)->where('function_role', $role->role_key)
                ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))->count();
            $derived = count(CustomRole::descendants($role->role_key, $this->access->roles($role->organization_id)));
            $mapped = AccessConfiguration::query()->where('organization_id', $role->organization_id)
                ->whereIn('state', [AccessConfiguration::PUBLISHED, ...AccessConfiguration::OPEN])->get()
                ->filter(fn (AccessConfiguration $c) => array_key_exists($role->role_key, $c->content))->count();
            if ($assigned + $derived + $mapped > 0) {
                $this->refuse("An der Rolle hängen noch {$assigned} Zuweisung(en), {$derived} abgeleitete Rolle(n) und {$mapped} Zuordnung(en) (R24).");
            }
            $role->forceFill(['archived_at' => $now, 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    /** Änderungen an eigenen Rollen einer Organisation nacheinander, auch gegen die Vergabe ({@see RoleAssignments}). */
    private function hold(string $organizationId): void
    {
        Organization::query()->whereKey($organizationId)->lockForUpdate()->first();
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_role', $message);
    }
}
