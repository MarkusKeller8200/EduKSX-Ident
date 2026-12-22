<?php

namespace App\Http\Controllers\Zitadel;

use App\Accounts\AccountLinker;
use App\Claims\ClaimsBuilder;
use App\Claims\RoleClaimBuilder;
use App\Models\ConnectedModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Actions v2 `preuserinfo` / `preaccesstoken` (#4): ergänzt die Claims eduksx_orgs und eduksx_roles. Verknüpft dabei
 * ein Edulog-Konto mit seiner Zitadel-Kennung (`sub`), sobald Zitadel sie kennt; das Verknüpfen ist fest gegen
 * gleichzeitige Aufrufe zweier Instanzen (#62, siehe AccountLinker). Ohne Konto (kein Vorschlag, #82) leere Claims:
 * Das Modul zeigt «Zugang wartet auf Bestätigung», Ident legt nichts an. Name und E-Mail aus Zitadel liest die Brücke
 * hier nicht mehr.
 *
 * Claim Version 2 (#36, E22, E23): Gehört die Client-ID der Anmeldung (`application.client_id`) zu einem Modul mit
 * freigegebenem Berechtigungsmanifest, gibt es nur `eduksx_orgs` und `eduksx_roles` Version 2 für genau dieses Modul
 * und eine Organisation ({@see RoleClaimBuilder}); sonst wie bisher Version 1 (Auflage A9). Die Organisation fordert
 * das Modul mit dem Scope `urn:eduksx:org:<ID>` an; ohne Scope gilt sie nur, wenn es genau eine gibt. Hat das Konto im
 * Modul eine Plattformrolle, kommt `eduksx_platform` dazu (E61), unabhängig von der Organisation.
 */
final class ClaimsController
{
    /** Scope, mit dem ein Modul die Organisation des Tokens anfordert (E23). */
    public const ORG_SCOPE = 'urn:eduksx:org:';

    public function __invoke(Request $request, ClaimsBuilder $claims, AccountLinker $accounts, RoleClaimBuilder $v2): JsonResponse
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

        $module = $this->module($request);
        $manifest = $module === null ? null : $v2->manifestFor($module);
        if ($module !== null && $manifest !== null) {
            $c = $account === null ? ['eduksx_orgs' => []]
                : $v2->build($account, $module, self::requestedOrganizations($request), Carbon::now()->toDateTimeImmutable());
            $out = [['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']]];
            if (isset($c['eduksx_roles'])) {
                $out[] = ['key' => 'eduksx_roles', 'value' => $c['eduksx_roles']];
            }
            $platform = $account === null ? null : $v2->platform($account, $module, Carbon::now()->toDateTimeImmutable());
            if ($platform !== null) {
                $out[] = ['key' => 'eduksx_platform', 'value' => $platform];
            }

            return response()->json(['append_claims' => $out]);
        }

        // abgeschaltetes Modul: keine Rollen, auch nicht die aller Module aus Version 1 (Hinweis H2)
        $c = $account === null || ($module !== null && ! $module->active) ? ClaimsBuilder::empty() : $claims->forAccount($account);

        return response()->json(['append_claims' => [
            ['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']],
            ['key' => 'eduksx_roles', 'value' => $c['eduksx_roles']],
        ]]);
    }

    private function module(Request $request): ?ConnectedModule
    {
        $client = $request->input('application.client_id');

        return is_string($client) && $client !== '' ? ConnectedModule::query()->where('oidc_client_id', $client)->first() : null;
    }

    /**
     * Angeforderte Organisationen aus den Scopes der Anmeldung (Liste oder Text mit Leerzeichen).
     *
     * @return list<string>
     */
    public static function requestedOrganizations(Request $request): array
    {
        $scopes = [];
        foreach (['scopes', 'scope', 'userinfo.scope'] as $key) {
            $value = $request->input($key);
            $scopes = [...$scopes, ...(is_array($value) ? $value : (is_string($value) ? (preg_split('/\s+/', $value) ?: []) : []))];
        }
        $out = [];
        foreach ($scopes as $scope) {
            if (is_string($scope) && str_starts_with($scope, self::ORG_SCOPE)) {
                $id = substr($scope, strlen(self::ORG_SCOPE));
                if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1) {
                    $out[] = strtolower($id);
                }
            }
        }

        return array_values(array_unique($out));
    }
}
