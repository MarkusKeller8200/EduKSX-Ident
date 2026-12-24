<?php

namespace App\Portal;

use App\Access\MemberModules;
use App\Models\Account;
use App\Models\Membership;

/**
 * Module für den Modulwechsel in der Kopfzeile (#201). Nur Schlüssel, Name und Adresse, keine Rollen (Auflage D5) und kein
 * Symbol, denn die Seiten des Portals laden nichts von fremden Adressen.
 */
final class PortalModules
{
    public function __construct(private readonly MemberModules $modules) {}

    /** @return list<array{key: string, name: string, url: string}> */
    public function of(Account $account, string $organizationId): array
    {
        $membership = Membership::query()->where('account_id', $account->id)->where('organization_id', $organizationId)->where('status', Membership::CONFIRMED)->first();

        return $membership === null ? [] : array_map(fn (array $m): array => ['key' => $m['module']->module_key, 'name' => $m['name'], 'url' => rtrim($m['module']->base_url, '/')],
            $this->modules->of($account, $membership));
    }
}
