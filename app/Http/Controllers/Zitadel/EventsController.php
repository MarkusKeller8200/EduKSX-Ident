<?php

namespace App\Http\Controllers\Zitadel;

use App\Models\Account;
use App\Outbox\IdentEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ereignisse aus Zitadel (#6, #10, Actions v2): Zuordnung nach `ident.events.zitadel`. `user.removed` löscht Konto und
 * Zugehörigkeiten (Löschen von Personendaten, DB-Standard B3) und meldet `ident.user.deleted`; Sperren und Änderungen
 * melden `ident.user.disabled` bzw. `ident.user.updated`. Unbekannte Konten und Arten: 204 ohne Wirkung.
 */
final class EventsController
{
    public function __invoke(Request $request, IdentEvents $events): Response
    {
        $type = (string) $request->input('event_type');
        $userId = (string) $request->input('aggregateID');
        $verb = ((array) config('ident.events.zitadel', []))[$type] ?? null;
        if (! is_string($verb) || $userId === '') {
            return response()->noContent();
        }
        $accounts = Account::query()->where('issuer', config('ident.issuer'))->where('subject', $userId)->get();
        DB::transaction(function () use ($accounts, $events, $verb) {
            foreach ($accounts as $account) {
                $events->user($verb, $account);
                if ($verb === 'deleted') {
                    $account->delete();
                }
            }
        });
        Log::info('ident.zitadel.event', ['type' => $type, 'subject_hash' => hash('sha256', $userId), 'accounts' => $accounts->count()]);

        return response()->noContent();
    }
}
