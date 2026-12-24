<?php

namespace App\Http\Controllers\Api;

use App\Access\MemberModules;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Zitadel\AccessToken;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * S7 (#64): `GET /api/v1/me/modules?organization=<UUID>` – Module, auf die die angemeldete Person in der gewählten
 * Organisation Zugriff hat. Anfrage mit dem Access-Token der Person aus Zitadel (Entscheid 18.12.2026). Antwort nach
 * EduKSX-Architektur `spec/v1/me-modules.schema.json`: je Modul nur Schlüssel, Name, Adresse und Symbol, keine Rollen
 * (Auflage D5), nicht zwischenspeichern (`no-store`).
 */
final class MeModulesController
{
    public function __invoke(Request $request, AccessToken $tokens, MemberModules $modules): JsonResponse
    {
        $token = (string) $request->bearerToken();
        if ($token === '') {
            throw new ProblemException(401, 'invalid_token', 'Das Token fehlt, ist ungültig oder abgelaufen.');
        }
        $claims = $tokens->verify($token);

        $organization = $request->query('organization');
        if (! is_string($organization) || ! Str::isUuid($organization)) {
            throw new ProblemException(400, 'invalid_organization', 'Parameter «organization» fehlt oder ist keine UUID.');
        }

        $account = Account::query()->where('issuer', config('ident.issuer'))->where('subject', (string) $claims['sub'])->first();
        $membership = $account === null ? null : Membership::query()->where('account_id', $account->id)
            ->where('organization_id', $organization)->where('status', Membership::CONFIRMED)->first();
        if ($account === null || $membership === null) {
            // gleiche Antwort für unbekanntes Konto und fremde Organisation: nichts über andere preisgeben
            throw new ProblemException(403, 'not_a_member', 'Keine bestätigte Zugehörigkeit zu dieser Organisation.');
        }

        $entries = array_map(fn (array $m): array => self::entry($m['module'], $m['name']), $modules->of($account, $membership));

        return response()->json(['organization' => $organization, 'modules' => $entries])
            ->header('Cache-Control', 'no-store');
    }

    /** @return array{module: string, name: string, url: string, icon?: string} */
    private static function entry(ConnectedModule $module, string $name): array
    {
        $manifest = $module->manifest ?? [];
        $base = rtrim($module->base_url, '/');
        $entry = ['module' => $module->module_key, 'name' => $name, 'url' => $base];
        $icon = $manifest['icon'] ?? null;
        if (is_string($icon) && str_starts_with($icon, 'https://')) {
            $entry['icon'] = $icon;
        } elseif (is_string($icon) && str_starts_with($icon, '/') && ! str_starts_with($icon, '//')) {
            $entry['icon'] = $base.$icon;
        }

        return $entry;
    }
}
