<?php

namespace App\Outbox;

use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;

/**
 * Die Ereignisarten von Ident (#10, Plattform S4) mit ihrem Inhalt: nur IDs, Organisations- und Modulrollen, keine
 * Namen und keine E-Mail-Adressen. Aufrufen innerhalb der Transaktion der Änderung (Ausgangswarteschlange, #9).
 */
final class IdentEvents
{
    public function __construct(private readonly Outbox $outbox) {}

    /** ident.user.updated, .disabled oder .deleted; ohne Zitadel-Kennung (`sub`) gibt es kein Ereignis. */
    public function user(string $verb, Account $account): void
    {
        if ($account->subject === null || $account->subject === '') {
            return;
        }
        $this->outbox->record("ident.user.{$verb}", ['user_id' => $account->id, 'subject' => $account->subject], $account->id);
    }

    /** ident.organization.created, .updated oder .deleted. */
    public function organization(string $verb, Organization $organization): void
    {
        $this->outbox->record("ident.organization.{$verb}", ['organization_id' => $organization->id], $organization->id);
    }

    /** ident.membership.added oder .removed. */
    public function membership(string $verb, Membership $membership): void
    {
        $this->outbox->record("ident.membership.{$verb}", ['organization_id' => $membership->organization_id,
            'user_id' => $membership->account_id, 'role' => $membership->org_role], $membership->account_id);
    }

    /**
     * ident.role.changed je Modul, dessen Rollen sich geändert haben, nur an dieses Modul.
     *
     * @param  array<string, list<string>>  $before
     * @param  array<string, list<string>>  $after
     */
    public function rolesChanged(Membership $membership, array $before, array $after): void
    {
        $modules = array_unique([...array_keys($before), ...array_keys($after)]);
        sort($modules);
        foreach ($modules as $module) {
            $old = $before[$module] ?? [];
            $new = $after[$module] ?? [];
            sort($old);
            sort($new);
            if ($old === $new) {
                continue;
            }
            $this->outbox->record('ident.role.changed', ['user_id' => $membership->account_id,
                'organization_id' => $membership->organization_id, 'module' => $module, 'roles' => $new],
                $membership->account_id, $module);
        }
    }
}
