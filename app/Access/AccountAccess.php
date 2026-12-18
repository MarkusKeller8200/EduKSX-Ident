<?php

namespace App\Access;

use App\Models\Account;
use App\Models\RoleAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Sperre, Freigabe und Löschung eines Kontos im Sperrstand (#36, R37, E52, E57): nur an die Module, in denen das Konto
 * in der jeweiligen Organisation Zuweisungen hat (Auflage A10), mit dem `sub` als einziger Kennung. Ein Konto ohne
 * Zitadel-Kennung kann kein Token haben und wird nicht gemeldet. Eine Freigabe geht nur dorthin, wo eine Sperre steht.
 */
final class AccountAccess
{
    public function __construct(private readonly RoleAssignments $assignments, private readonly AccessChanges $changes) {}

    /** @param  'locked'|'unlocked'|'revoked'  $effect */
    public function changed(Account $account, string $effect): void
    {
        $subject = $account->subject;
        if ($subject === null || $subject === '') {
            return;
        }
        $byOrganization = [];
        $assignments = RoleAssignment::query()->where('account_id', $account->id)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->get();
        foreach ($assignments as $assignment) {
            foreach ($this->assignments->modulesOf($assignment) as $module) {
                $byOrganization[(string) $assignment->organization_id][$module] = true;
            }
        }
        foreach ($byOrganization as $organizationId => $modules) {
            $modules = array_keys($modules);
            if ($effect === 'unlocked') {
                $modules = array_values(array_filter($modules, fn (string $m) => $this->locked($organizationId, $m, $subject)));
            }
            if ($modules !== []) {
                $this->changes->record($organizationId, 'account', $effect, $subject, $modules);
            }
        }
    }

    private function locked(string $organizationId, string $module, string $subject): bool
    {
        $last = DB::table('access_changes')->where('organization_id', strtolower($organizationId))->where('module', $module)
            ->where('kind', 'account')->where('ref', $subject)->orderByDesc('security_version')->value('effect');

        return $last === 'locked';
    }
}
