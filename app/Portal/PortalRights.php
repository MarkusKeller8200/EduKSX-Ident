<?php

namespace App\Portal;

use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Support\Facades\DB;

/**
 * Rechte im Portal (#150, VS3): keine eigenen Rollen, nur die Vorlage `access.*` des Core aus den wirksamen
 * Zuweisungen in Ident. Bei jeder Anfrage neu gelesen, zusammen mit Sperrstand und Zugehörigkeit. Es zählt der genaue
 * Rollenschlüssel und nur eine Zuweisung für die ganze Organisation (E27); eigene Rollen erben diese Rechte nicht.
 */
final class PortalRights
{
    public function __construct(private readonly RoleAssignments $assignments) {}

    public static function locked(Account $account): bool
    {
        return DB::table('account_locks')->where('account_id', $account->id)->exists();
    }

    /** @return list<string> Rechte `access.*` des Kontos in der Organisation */
    public function of(Account $account, Organization $organization): array
    {
        $member = Membership::query()->where('account_id', $account->id)->where('organization_id', $organization->id)
            ->where('status', Membership::CONFIRMED)->exists();
        if (! $member || self::locked($account)) {
            return [];
        }
        $rights = [];
        foreach ($this->assignments->effective($account, (string) $organization->id) as $assignment) {
            if (array_keys($assignment->scopes) === ['organization']) {
                $rights = [...$rights, ...AccessAdministration::rights($assignment->function_role)];
            }
        }

        return array_values(array_unique($rights));
    }
}
