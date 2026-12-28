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
    public function __construct(private readonly RoleAssignments $assignments, private readonly AccessChanges $changes, private readonly Staffing $staffing,
        private readonly AccessNotices $notices, private readonly PlatformAssignments $platform, private readonly ServiceGrants $services) {}

    /** Ursachen einer Sperre aus Zitadel: deaktiviert bzw. Passwortsperre. */
    public const CAUSES = ['deactivated', 'locked'];

    /**
     * Sperre aus Zitadel mit ihrer Ursache festhalten und an die Module melden. Eine Freigabe hebt nur ihre eigene
     * Ursache auf; erst wenn keine mehr besteht, geht `unlocked` hinaus (Ende der Passwortsperre gibt ein
     * deaktiviertes Konto nicht frei).
     *
     * @param  'deactivated'|'locked'  $cause
     */
    public function lock(Account $account, string $cause): void
    {
        Account::query()->whereKey($account->id)->lockForUpdate()->first();   // Sperre und Freigabe nacheinander (zwei Instanzen)
        $wasLocked = DB::table('account_locks')->where('account_id', $account->id)->exists();
        DB::table('account_locks')->insertOrIgnore(['account_id' => $account->id, 'cause' => $cause, 'created_at' => now()]);
        if (! $wasLocked) {
            $this->services->accountLocked($account);   // Dienste, für die das Konto verantwortlich ist (#132, MX15)
            $this->changed($account, 'locked');   // schon gesperrt: keine neue Meldung
        }
    }

    /** @param  'deactivated'|'locked'  $cause */
    public function unlock(Account $account, string $cause): void
    {
        Account::query()->whereKey($account->id)->lockForUpdate()->first();
        DB::table('account_locks')->where('account_id', $account->id)->where('cause', $cause)->delete();
        if (DB::table('account_locks')->where('account_id', $account->id)->doesntExist()) {
            $this->changed($account, 'unlocked');
        }
    }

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
            if ($effect !== 'unlocked') {
                $this->staffing->recordLossOf($assignment);   // Sperre oder Löschung des Kontos (#102, EA7)
            }
            if ($assignment->state === RoleAssignment::ACTIVE && $this->assignments->notifiable($assignment->function_role, (string) $assignment->organization_id)) {
                // Meldung an die Schule auch bei Sperre, Freigabe und Löschung des Kontos (#95, HI12)
                $this->notices->forAssignment($assignment, $effect === 'unlocked' ? 'granted' : 'withdrawn');
            }
            foreach ($this->assignments->modulesOf($assignment) as $module) {
                $byOrganization[strtolower((string) $assignment->organization_id)][$module] = true;
            }
        }
        foreach (ModuleRoleUpkeep::modulesOf($account) as $organizationId => $modules) {
            $byOrganization[$organizationId] = [...$byOrganization[$organizationId] ?? [], ...array_fill_keys($modules, true)];   // Rollen aus dem Modul (#183)
        }
        if ($effect !== 'locked') {
            // auch dort, wo noch eine Sperre des Kontos steht, aber keine Zuweisung mehr (Auflage B2): sonst bliebe sie
            // mit dem `sub` dauerhaft im Verlauf, und eine später neu vergebene Rolle wäre im Modul gesperrt
            $locks = DB::table('access_changes')->where('kind', 'account')->where('ref', $subject)
                ->select('organization_id', 'module')->distinct()->get();
            foreach ($locks as $lock) {
                if ($this->locked((string) $lock->organization_id, (string) $lock->module, $subject)) {
                    $byOrganization[strtolower((string) $lock->organization_id)][(string) $lock->module] = true;
                }
            }
        }
        ksort($byOrganization);   // feste Reihenfolge der Sperren gegen gegenseitiges Blockieren
        foreach ($byOrganization as $organizationId => $modules) {
            $modules = array_keys($modules);
            sort($modules);
            if ($effect === 'unlocked') {
                $modules = array_values(array_filter($modules, fn (string $m) => $this->locked($organizationId, $m, $subject)));
            }
            if ($modules !== []) {
                $this->changes->record($organizationId, 'account', $effect, $subject, $modules);
            }
        }
        $this->platformChanged($account, $effect, $subject);
    }

    /** Dasselbe für den Stand der Plattform (E62): nach den Organisationen, je Modul mit einer Plattformrolle des Kontos. */
    private function platformChanged(Account $account, string $effect, string $subject): void
    {
        $modules = $this->platform->modulesOf($account);
        if ($effect !== 'locked') {   // auch Module ohne Rolle, in denen die Sperre noch steht
            $modules = [...$modules, ...DB::table('platform_access_changes')->where('kind', 'account')->where('ref', $subject)
                ->distinct()->pluck('module')->filter(fn ($m) => $this->locked(null, (string) $m, $subject))->all()];
        }
        if ($effect === 'unlocked') {
            $modules = array_filter($modules, fn (string $m) => $this->locked(null, $m, $subject));
        }
        $modules = array_unique($modules);
        if ($modules !== []) {
            $this->changes->record(null, 'account', $effect, $subject, array_values($modules));
        }
    }

    private function locked(?string $organizationId, string $module, string $subject): bool
    {
        $last = DB::table($organizationId === null ? 'platform_access_changes' : 'access_changes')
            ->when($organizationId !== null, fn ($q) => $q->where('organization_id', strtolower((string) $organizationId)))->where('module', $module)
            ->where('kind', 'account')->where('ref', $subject)->orderByDesc('security_version')->value('effect');

        return $last === 'locked';
    }
}
