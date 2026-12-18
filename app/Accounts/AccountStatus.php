<?php

namespace App\Accounts;

use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleInstance;
use Illuminate\Support\Str;

/**
 * Bestandsabgleich (#92, KONZEPT-BESTANDSABGLEICH §4.1, BA9, BA10): Status je Paar aus Subjekt und Organisation für
 * die anfragende Instanz. Reihenfolge der Prüfung:
 *
 * 1. Organisation gehört nicht zur Instanz (oder besteht nicht) → `removed`, ohne das Konto nachzuschlagen (R3),
 * 2. kein Konto zu Aussteller und Subjekt → `unknown`,
 * 3. keine bestätigte Zugehörigkeit zu dieser Organisation → `removed`,
 * 4. keine Rolle des Moduls der Instanz an genau dieser Zugehörigkeit → `unassigned` (R2),
 * 5. sonst `active`.
 *
 * Zwei Abfragen für alle Paare (Konten, Zugehörigkeiten mit Rollen des Moduls). Nichts wird gespeichert.
 */
final class AccountStatus
{
    public const ACTIVE = 'active';

    public const UNASSIGNED = 'unassigned';

    public const REMOVED = 'removed';

    public const UNKNOWN = 'unknown';

    /**
     * @param  list<array{subject: string, organization_id: string}>  $pairs  geprüft; Organisation wird so zurückgegeben, wie gesendet
     * @return list<array{subject: string, organization_id: string, status: string}>
     */
    public function resolve(ModuleInstance $instance, string $issuer, array $pairs): array
    {
        $own = array_flip(array_map('strtolower', $instance->organizationIds()));
        $subjects = [];
        foreach ($pairs as $pair) {
            if (isset($own[strtolower($pair['organization_id'])])) {
                $subjects[$pair['subject']] = true;
            }
        }

        $accounts = [];
        // Subjekte aus Ziffern würden als Schlüssel zu int: als Text binden
        foreach (array_chunk(array_map('strval', array_keys($subjects)), 500) as $chunk) {
            foreach (Account::query()->where('issuer', $issuer)->whereIn('subject', $chunk)->get(['id', 'subject']) as $account) {
                $accounts[(string) $account->subject] = (string) $account->id;
            }
        }

        $memberships = [];
        if ($accounts !== []) {
            $module = $instance->module->module_key;
            Membership::query()->whereIn('account_id', array_values($accounts))
                ->whereIn('organization_id', array_keys($own))->where('status', Membership::CONFIRMED)
                ->withCount(['moduleRoles' => fn ($q) => $q->where('module', $module)])
                ->get(['id', 'account_id', 'organization_id'])
                ->each(function (Membership $m) use (&$memberships) {
                    $memberships[$m->account_id.'|'.Str::lower((string) $m->organization_id)] = (int) $m->getAttribute('module_roles_count') > 0;
                });
        }

        $result = [];
        foreach ($pairs as $pair) {
            $org = strtolower($pair['organization_id']);
            $account = $accounts[$pair['subject']] ?? null;
            $status = match (true) {
                ! isset($own[$org]) => self::REMOVED,
                $account === null => self::UNKNOWN,
                ! isset($memberships[$account.'|'.$org]) => self::REMOVED,
                ! $memberships[$account.'|'.$org] => self::UNASSIGNED,
                default => self::ACTIVE,
            };
            $result[] = ['subject' => $pair['subject'], 'organization_id' => $pair['organization_id'], 'status' => $status];
        }

        return $result;
    }

    /** Bestand der Instanz für die Mengenbegrenzung: bestätigte Zugehörigkeiten in ihren Organisationen. */
    public function inventory(ModuleInstance $instance): int
    {
        return Membership::query()->whereIn('organization_id', $instance->organizationIds())
            ->where('status', Membership::CONFIRMED)->count();
    }
}
