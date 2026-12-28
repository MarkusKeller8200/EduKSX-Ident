<?php

namespace App\Http\Controllers\Zitadel;

use App\Access\AccountAccess;
use App\Accounts\AccountErasure;
use App\Accounts\DeletionRegister;
use App\Models\Account;
use App\Outbox\IdentEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ereignisse aus Zitadel (#6, #10, Actions v2): Zuordnung nach `ident.events.zitadel`. `user.removed` löscht Konto und
 * Zugehörigkeiten (Löschen von Personendaten, DB-Standard B3, AccountErasure: Löschregister und Historie, #13, #81)
 * und meldet `ident.user.deleted`; Sperren und Änderungen melden `ident.user.disabled` bzw. `ident.user.updated`. Unbekannte Konten und Arten: 204 ohne Wirkung.
 */
final class EventsController
{
    /** Zitadel-Arten, die ein Konto sperren, mit ihrer Ursache (Sperrstand, #36). */
    public const LOCKING = ['user.deactivated' => 'deactivated', 'user.locked' => 'locked'];

    /** Zitadel-Arten, die genau diese Ursache wieder aufheben. */
    public const UNLOCKING = ['user.reactivated' => 'deactivated', 'user.unlocked' => 'locked'];

    public function __invoke(Request $request, IdentEvents $events, AccountErasure $erasure, AccountAccess $access): Response
    {
        $type = (string) $request->input('event_type');
        $userId = (string) $request->input('aggregateID');
        $verb = ((array) config('ident.events.zitadel', []))[$type] ?? null;
        if (! is_string($verb) || $userId === '') {
            return response()->noContent();
        }
        // dreimal versuchen: Ob der Anmeldedienst eine gescheiterte Meldung wiederholt, ist nicht belegt, und eine Sperre darf nicht verloren gehen
        $count = DB::transaction(function () use ($userId, $events, $verb, $erasure, $access, $type): int {
            $accounts = Account::query()->where('issuer', config('ident.issuer'))->where('subject', $userId)->get();
            foreach ($accounts as $account) {
                $events->user($verb, $account);
                if ($verb === 'deleted') {
                    $erasure->erase($account, DeletionRegister::REASON_ZITADEL_REMOVED);
                } elseif (isset(self::LOCKING[$type])) {
                    $access->lock($account, self::LOCKING[$type]);   // Sperre sofort an die Module (R37, E52)
                } elseif (isset(self::UNLOCKING[$type])) {
                    $access->unlock($account, self::UNLOCKING[$type]);
                }
            }

            return $accounts->count();
        }, 3);
        Log::info('ident.zitadel.event', ['type' => $type, 'subject_hash' => hash('sha256', $userId), 'accounts' => $count]);

        return response()->noContent();
    }
}
