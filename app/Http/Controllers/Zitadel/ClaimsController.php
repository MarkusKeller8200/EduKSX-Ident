<?php

namespace App\Http\Controllers\Zitadel;

use App\Accounts\AccountLinker;
use App\Claims\ClaimsBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Actions v2 `preuserinfo` / `preaccesstoken` (#4): ergänzt die Claims eduksx_orgs und eduksx_roles. Verknüpft dabei
 * ein Edulog-Konto mit seiner Zitadel-Kennung (`sub`), sobald Zitadel sie kennt. Anlegen und Verknüpfen sind fest gegen
 * gleichzeitige Aufrufe zweier Instanzen (#62, siehe AccountLinker).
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

        $account = $accounts->forZitadelUser($issuer, $subject, is_string($techId) ? $techId : null,
            $this->text($request->input('userinfo.name')), $this->text($request->input('userinfo.email')));

        $c = $claims->forAccount($account);

        return response()->json(['append_claims' => [
            ['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']],
            ['key' => 'eduksx_roles', 'value' => $c['eduksx_roles']],
        ]]);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
