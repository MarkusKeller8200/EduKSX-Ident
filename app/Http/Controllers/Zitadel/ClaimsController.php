<?php

namespace App\Http\Controllers\Zitadel;

use App\Accounts\AccountLinker;
use App\Claims\ClaimsBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Actions v2 `preuserinfo` / `preaccesstoken` (#4): ergänzt die Claims eduksx_orgs und eduksx_roles. Verknüpft dabei
 * ein Edulog-Konto mit seiner Zitadel-Kennung (`sub`), sobald Zitadel sie kennt; das Verknüpfen ist fest gegen
 * gleichzeitige Aufrufe zweier Instanzen (#62, siehe AccountLinker). Ohne Konto (kein Vorschlag, #82) leere Claims:
 * Das Modul zeigt «Zugang wartet auf Bestätigung», Ident legt nichts an. Name und E-Mail aus Zitadel liest die Brücke
 * hier nicht mehr.
 */
final class ClaimsController
{
    public function __invoke(Request $request, ClaimsBuilder $claims, AccountLinker $accounts): JsonResponse
    {
        $subject = (string) $request->input('user.id', $request->input('userinfo.sub', ''));
        $issuer = (string) config('ident.issuer');
        $techId = null;
        foreach ((array) $request->input('user_metadata', []) as $meta) {
            if (($meta['key'] ?? '') === 'edulog_techid') {
                $techId = json_decode((string) base64_decode((string) ($meta['value'] ?? ''), true), true);
            }
        }

        $account = $accounts->forZitadelUser($issuer, $subject, is_string($techId) ? $techId : null);

        $c = $account === null ? ClaimsBuilder::empty() : $claims->forAccount($account);

        return response()->json(['append_claims' => [
            ['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']],
            ['key' => 'eduksx_roles', 'value' => $c['eduksx_roles']],
        ]]);
    }
}
