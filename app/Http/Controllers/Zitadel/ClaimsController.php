<?php

namespace App\Http\Controllers\Zitadel;

use App\Access\AccessRegister;
use App\Access\ModuleSessions;
use App\Accounts\AccountLinker;
use App\Claims\ClaimsBuilder;
use App\Claims\ProfileGuard;
use App\Claims\RoleClaimBuilder;
use App\Claims\ServiceClaimBuilder;
use App\Claims\TokenRefused;
use App\Instances\ClientBindings;
use App\Instances\ClientPermits;
use App\Instances\LoginServiceClients;
use App\Instances\UnlistedClients;
use App\Models\Account;
use App\Models\ClientPermit;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Passkeys\EnforcementStates;
use App\Passkeys\PasskeyDuty;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Actions v2 `preuserinfo` / `preaccesstoken` (#4): ergänzt die Claims eduksx_orgs und eduksx_roles. Verknüpft dabei
 * ein Edulog-Konto mit seiner Zitadel-Kennung (`sub`), sobald Zitadel sie kennt; das Verknüpfen ist fest gegen
 * gleichzeitige Aufrufe zweier Instanzen (#62, siehe AccountLinker). Ohne Konto (kein Vorschlag, #82) leere Claims:
 * Das Modul zeigt «Zugang wartet auf Bestätigung», Ident legt nichts an. Name und E-Mail aus Zitadel liest die Brücke
 * hier nicht mehr.
 *
 * Token ohne Rollen und Profilangaben (#170): Ein Modul mit Berechtigungsmanifest erhält ohne Zuweisung kein Token, ausser
 * die Anwendung ist «nur Anmeldung» ({@see ClientPermits}). Name und Adresse nur nach {@see ProfileGuard}.
 *
 * Claim Version 2 (#36, E22, E23): Gehört die Client-ID der Anmeldung (`application.client_id`) zu einem Modul mit
 * freigegebenem Berechtigungsmanifest, gibt es nur `eduksx_orgs` und `eduksx_roles` Version 2 für genau dieses Modul
 * und eine Organisation ({@see RoleClaimBuilder}); sonst wie bisher Version 1 (Auflage A9). Die Organisation fordert
 * das Modul mit dem Scope `urn:eduksx:org:<ID>` an; ohne Scope gilt sie nur, wenn es genau eine gibt. Hat das Konto im
 * Modul eine Plattformrolle, kommt `eduksx_platform` dazu (E61), unabhängig von der Organisation.
 *
 * Feste Zuordnung (#162, KONZEPT-ANMELDUNG §4b): Ist oder war die Anwendung einer Organisation zugeordnet, entscheidet
 * allein diese Zuordnung, vor der Suche nach dem Modul. Stellt Ident kein Token aus ({@see TokenRefused}), bricht Zitadel
 * ab (`forwardedStatusCode`, setzt `interruptOnError` voraus); die Meldung lautet immer gleich (OA8).
 *
 * `eduksx_passkey_required` (#118, PM1, PM2): nur mit `preuserinfo` (ID-Token und Userinfo, nie Access-Token), nie für
 * Dienstkonten, nur für Clients, die es brauchen (PD6). Scheitert die Berechnung, fehlt das Merkmal: Das Modul behandelt
 * das Konto dann als unter der Pflicht (PM3), nie als befreit.
 *
 * Dienstkonten (#132, `user.machine`) gehen einen eigenen Weg ({@see ServiceClaimBuilder}): nie ein Konto, nie Claims
 * einer Person. Umgekehrt erhalten Personen nie `scope` oder die Art `service`.
 */
final class ClaimsController
{
    /** Scope, mit dem ein Modul die Organisation des Tokens anfordert (E23). */
    public const ORG_SCOPE = 'urn:eduksx:org:';

    /** Action, deren Claims im ID-Token stehen (Zitadel v4.22.1, internal/api/oidc/userinfo.go); `preaccesstoken` nie. */
    private const ID_TOKEN_FUNCTION = 'function/preuserinfo';

    /** Action, deren Claims im Zugriffstoken stehen. */
    private const ACCESS_TOKEN_FUNCTION = 'function/preaccesstoken';

    /** Zitadel bricht ab und zeigt der Person diese Meldung, immer dieselbe (OA8). */
    private const REFUSAL = ['forwardedStatusCode' => 403, 'forwardedErrorMessage' => TokenRefused::MESSAGE];

    public function __invoke(Request $request, ClaimsBuilder $claims, AccountLinker $accounts, RoleClaimBuilder $v2, PasskeyDuty $duty, EnforcementStates $states, ServiceClaimBuilder $services, ProfileGuard $profile, AccessRegister $register, ModuleSessions $sessions): JsonResponse
    {
        $subject = (string) $request->input('user.id', $request->input('userinfo.sub', ''));
        $issuer = (string) config('ident.issuer');
        if (is_array($request->input('user.machine'))) {
            // nur im Zugriffstoken und nie, wenn jemand anderes für den Dienst handelt (Token-Austausch, `actor`)
            $c = $request->input('function') === self::ACCESS_TOKEN_FUNCTION && $request->input('actor') === null
                ? $services->build($issuer, $subject) : [];

            return response()->json(['append_claims' => array_map(fn (string $key): array => ['key' => $key, 'value' => $c[$key]], array_keys($c))]);
        }
        $client = $request->input('application.client_id');
        $client = is_string($client) && $client !== '' ? $client : null;
        $binding = $client === null ? null : ClientBindings::forClient($client);
        $module = $binding === null ? $this->module($request) : null;
        $unlisted = $binding === null && $module === null;
        if ($unlisted) {
            if ($client !== null && LoginServiceClients::has($client)) {
                return response()->json(['append_claims' => []]);   // Anmeldedienst selbst: nie Organisationen oder Rollen (OA10)
            }
            UnlistedClients::count($client);
            if (UnlistedClients::refuses()) {
                return response()->json(self::REFUSAL);   // ohne Eintrag zur Person, auch nicht im Sicherheitsprotokoll
            }
        }

        $techId = null;
        foreach ((array) $request->input('user_metadata', []) as $meta) {
            if (($meta['key'] ?? '') === 'edulog_techid') {
                $techId = json_decode((string) base64_decode((string) ($meta['value'] ?? ''), true), true);
            }
        }

        $account = $accounts->forZitadelUser($issuer, $subject, is_string($techId) ? $techId : null);

        $requested = self::requestedOrganizations($request);
        if ($binding !== null) {
            try {
                $c = $v2->bound($account, $binding, $requested, Carbon::now()->toDateTimeImmutable());
                if ($binding->module !== null) {
                    $profile->assert((array) $request->input('userinfo', []), $binding->module, (string) $client, $binding->organization_id);
                }
            } catch (TokenRefused $e) {
                return $this->refused($e, $account, (string) $client);
            }
            self::note($request, $sessions, $account, $binding->module, $c['eduksx_roles']);

            return response()->json(['append_claims' => [
                ['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']],
                ['key' => 'eduksx_roles', 'value' => self::roles($request, $c['eduksx_roles'])],
                ...$this->passkey($request, $account, $binding->module, $duty, $states),
            ]]);
        }

        $manifest = $module === null ? null : $v2->manifestFor($module);
        $userinfo = (array) $request->input('userinfo', []);
        $passkey = $this->passkey($request, $account, $module, $duty, $states);
        if ($module !== null && $manifest !== null) {
            $platform = $account === null ? null : $v2->platform($account, $module, Carbon::now()->toDateTimeImmutable());
            try {
                try {
                    $c = $account === null ? throw new TokenRefused('unknown_account')
                        : $v2->build($account, $module, $requested, Carbon::now()->toDateTimeImmutable(), ClientPermits::has((string) $client, ClientPermit::LOGIN_ONLY));
                } catch (TokenRefused $e) {
                    // eine Plattformrolle gilt ohne Organisation (E61): Token nur mit ihr, nie bei gesperrtem Konto
                    $c = $platform !== null && $e->withoutOrganization() ? ['eduksx_orgs' => []] : throw $e;
                }
                $profile->assert($userinfo, $module, (string) $client, $c['eduksx_roles']['organization_id'] ?? null);
            } catch (TokenRefused $e) {
                return $this->refused($e, $account, (string) $client);
            }
            $out = [['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']]];
            if (isset($c['eduksx_roles'])) {
                self::note($request, $sessions, $account, $module, $c['eduksx_roles']);
                $out[] = ['key' => 'eduksx_roles', 'value' => self::roles($request, $c['eduksx_roles'])];
            }
            if ($platform !== null) {
                $out[] = ['key' => 'eduksx_platform', 'value' => $platform];
            }

            return response()->json(['append_claims' => [...$out, ...$passkey]]);
        }

        if ($module !== null) {
            try {
                if (! $module->active && $register->current($module) !== null) {
                    throw new TokenRefused('module_unavailable');   // nie ein Token ohne Rollen (OA4)
                }
                $profile->assert($userinfo, $module, (string) $client, null);
                if (ClientPermits::has((string) $client, ClientPermit::LOGIN_ONLY)) {   // auch ohne Manifest nie Version 1
                    return response()->json(['append_claims' => [['key' => 'eduksx_orgs', 'value' => $v2->loginOnly($account)['eduksx_orgs']], ...$passkey]]);
                }
            } catch (TokenRefused $e) {
                return $this->refused($e, $account, (string) $client);
            }
        }

        // abgeschaltetes Modul und Anwendung ohne Eintrag: keine Rollen, auch nicht die aller Module aus Version 1 (Hinweis H2, OA10)
        $c = $account === null || $unlisted || ($module !== null && ! $module->active) ? ClaimsBuilder::empty() : $claims->forAccount($account);

        return response()->json(['append_claims' => [
            ['key' => 'eduksx_orgs', 'value' => $c['eduksx_orgs']],
            ['key' => 'eduksx_roles', 'value' => $c['eduksx_roles']],
            ...$passkey,
        ]]);
    }

    /**
     * Kein Token. Im Sicherheitsprotokoll nur Konto-ID, Anwendung und Grund, gleiche höchstens einmal je Stunde und ohne
     * Organisation: Sonst sähe eine Schule in ihrem Protokoll Versuche fremder Personen (OA8).
     */
    private function refused(TokenRefused $e, ?Account $account, string $client): JsonResponse
    {
        $id = $account?->id;
        if (Cache::add('ident.token.refused.'.hash('sha256', "{$id}|{$client}|{$e->reason}"), 1, 3600)) {
            SecurityLog::record('ident.token.refused', null, ['account_id' => $id, 'client_id' => $client, 'reason' => $e->reason, 'result' => 'denied'], 'Brücke', Actor::system());
        }

        return response()->json(self::REFUSAL);
    }

    /**
     * Ausgesetzte Rollen (#183, VM21, VM22 l) nur dort, wo die Person selbst sie sieht (ID-Token, Userinfo derselben
     * Anwendung), nie im Zugriffstoken und nie nach einem Token-Austausch (`actor`). Ein einfach weitergereichtes
     * Zugriffstoken erkennt Ident nicht: Zitadel fragt dann gleich an. Darum hat das Aussetzen einen eigenen Schalter.
     *
     * @param  array<string, mixed>  $roles
     * @return array<string, mixed>
     */
    private static function roles(Request $request, array $roles): array
    {
        return $request->input('function') === self::ID_TOKEN_FUNCTION && $request->input('actor') === null ? $roles : array_diff_key($roles, ['suspended' => true]);
    }

    /**
     * Lieferung an diese Person festhalten (#183, VM22 k), ausser jemand anderes handelt für sie. Nur das Zugriffstoken zählt:
     * Zitadel ruft diese Action allein beim Ausstellen auf (Anmeldung, Erneuerung; Typ JWT). `preuserinfo` läuft auch bei
     * Userinfo und Introspection, die jeder Inhaber eines Tokens auslösen kann (v4.22.1, internal/api/oidc).
     *
     * @param  array<string, mixed>  $roles
     */
    private static function note(Request $request, ModuleSessions $sessions, ?Account $account, ?ConnectedModule $module, array $roles): void
    {
        if ($account !== null && $module !== null && is_string($roles['organization_id'] ?? null)
            && $request->input('function') === self::ACCESS_TOKEN_FUNCTION && $request->input('actor') === null) {
            $sessions->delivered($account, $module, $roles['organization_id']);
        }
    }

    /** @return list<array{key: string, value: bool}> */
    private function passkey(Request $request, ?Account $account, ?ConnectedModule $module, PasskeyDuty $duty, EnforcementStates $states): array
    {
        if ($request->input('function') !== self::ID_TOKEN_FUNCTION) {
            return [];
        }
        $client = $request->input('application.client_id');
        try {
            return $states->delivers(is_string($client) && $client !== '' ? $client : null, $module)
                ? [['key' => 'eduksx_passkey_required', 'value' => $account !== null && $duty->required($account)]] : [];
        } catch (Throwable $e) {
            Log::error('ident.passkeys.failed', ['exception' => $e::class]);   // ohne Angabe zum Konto (PM3)

            return [];
        }
    }

    private function module(Request $request): ?ConnectedModule
    {
        $client = $request->input('application.client_id');

        if (! is_string($client) || $client === '') {
            return null;
        }

        return ConnectedModule::query()->where('oidc_client_id', $client)->first()
            ?? ModuleInstance::query()->with('module')->where('oidc_client_id', $client)->first()?->module;   // eigener Client einer Instanz (#130)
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
