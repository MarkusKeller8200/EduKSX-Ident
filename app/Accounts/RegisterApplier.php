<?php

namespace App\Accounts;

use App\Models\Account;
use App\Models\Membership;
use App\Models\OutboxEvent;
use App\Outbox\IdentEvents;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Löschregister nach dem Zurückspielen einer Sicherung anwenden (#84, DB-Standard B3 Nr. 3, Auflagen M1, M2, M9):
 *
 * 1. alle Einträge lesen (wirft bei falschem Schlüssel: dann bleibt Ident angehalten),
 * 2. je noch vorhandenem Konto in einer eigenen Transaktion: Grund `unlinked_expired`, aber inzwischen verknüpft →
 *    überspringen (Commit damals gescheitert); sonst offene Ausgangs-Ereignisse des Kontos verwerfen, die
 *    Löschereignisse erneut erzeugen (`ident.user.deleted`, bei Konten ohne `subject` `membership.removed` und
 *    `role.changed` je bestätigter Zugehörigkeit) und das Konto löschen wie `AccountErasure`, ohne neuen Eintrag,
 * 3. erst am Schluss Zähler, neue `state_id` und Wächterkennung setzen.
 *
 * Das Anwenden gilt als Vorfall (KONZEPT-NOTFALL §4): Protokoll `ident.register.applied` (critical, für den
 * Morgenbericht) und Sicherheitsprotokoll (`ident.deletion_register.applied`, Handelnde «system»), beide nur mit
 * Anzahlen – keine Konto-IDs.
 */
final class RegisterApplier
{
    public function __construct(
        private readonly DeletionRegister $register,
        private readonly RegisterGuard $guard,
        private readonly AccountErasure $erasure,
        private readonly IdentEvents $events,
    ) {}

    /** @return array{entries: int, deleted: int, skipped: int, state_id: string} */
    public function apply(): array
    {
        $entries = $this->register->entries();
        $reasons = [];
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'account') {
                // gilt ein Eintrag «Zitadel gelöscht», schlägt er «nie verknüpft» (dann ist das Konto sicher weg)
                $id = $entry['id'];
                $reasons[$id] = ($reasons[$id] ?? null) === DeletionRegister::REASON_ZITADEL_REMOVED
                    ? DeletionRegister::REASON_ZITADEL_REMOVED : $entry['reason'];
            }
        }

        $deleted = 0;
        $skipped = 0;
        foreach (array_chunk(array_keys($reasons), 500, true) as $chunk) {
            $present = Account::query()->whereIn('id', $chunk)->pluck('id')->all();
            foreach ($present as $id) {
                $result = $this->erase((string) $id, $reasons[(string) $id]);
                $deleted += $result === 'deleted' ? 1 : 0;
                $skipped += $result === 'skipped' ? 1 : 0;
            }
        }

        $stateId = $this->guard->markApplied();
        $counts = ['entries' => count($entries), 'deleted' => $deleted, 'skipped' => $skipped];
        Log::critical('ident.register.applied', $counts);
        SecurityLog::record('ident.deletion_register.applied', null, $counts,
            'Löschregister nach Zurückspielen angewendet', Actor::system());

        return $counts + ['state_id' => $stateId];
    }

    private function erase(string $id, string $reason): string
    {
        return DB::transaction(function () use ($id, $reason) {
            $account = Account::query()->whereKey($id)->lockForUpdate()->first();
            if ($account === null) {
                return 'gone';
            }
            $linked = $account->subject !== null && $account->subject !== '';
            if ($reason === DeletionRegister::REASON_UNLINKED && $linked) {
                return 'skipped';
            }
            // alte, noch nicht zugestellte Ereignisse der Person aus der Sicherung verwerfen (M1)
            OutboxEvent::query()->where('subject', $id)->delete();
            if ($linked) {
                $this->events->user('deleted', $account);
            } else {
                $confirmed = $account->memberships()->where('status', Membership::CONFIRMED)->with('moduleRoles')->get();
                foreach ($confirmed as $membership) {
                    $before = [];
                    foreach ($membership->moduleRoles as $role) {
                        $before[$role->module][] = $role->role;
                    }
                    $this->events->membership('removed', $membership);
                    $this->events->rolesChanged($membership, $before, []);
                }
            }
            $this->erasure->erase($account, $reason, register: false);

            return 'deleted';
        });
    }
}
