<?php

namespace App\Claims;

use App\Access\AccessRegister;
use App\Access\AccessRole;
use App\Access\OrganizationAccess;
use App\Instances\ClientPermits;
use App\Models\ClientPermit;
use App\Models\ConnectedModule;

/**
 * Name und Adresse gehen nur an Anwendungen, für deren Modul die Schule die Zugangsrolle freigegeben hat (#170,
 * KONZEPT-ANMELDUNG FA8, KONZEPT-ROLLEN GR3).
 *
 * Zitadel legt die Angaben nach den angeforderten Scopes in das Token, bevor es Ident fragt, und Ident kann sie nicht
 * daraus entfernen (v4.22.1, internal/api/oidc/userinfo.go). Enthält die Anfrage sie zu Unrecht, gibt es darum kein Token.
 * Gelesen werden nur die Namen der Felder, nie deren Inhalt.
 */
final class ProfileGuard
{
    /** Scopes `email`, `profile`, `phone` und `address` (OpenID Connect Core 5.4). */
    private const EMAIL = ['email', 'email_verified'];

    private const PROFILE = ['name', 'given_name', 'family_name', 'middle_name', 'nickname', 'preferred_username', 'profile', 'picture', 'website',
        'gender', 'birthdate', 'zoneinfo', 'locale', 'updated_at', 'phone_number', 'phone_number_verified', 'address'];

    /** Angaben von Zitadel zur Person, z. B. Metadaten mit der Kennung aus Edulog. */
    private const ZITADEL_USER = 'urn:zitadel:iam:user:';

    public function __construct(private readonly AccessRegister $register, private readonly OrganizationAccess $access) {}

    /**
     * @param  array<array-key, mixed>  $userinfo  Angaben, die Zitadel ausliefern würde
     * @param  ?string  $organizationId  Organisation des Tokens
     */
    public function assert(array $userinfo, ConnectedModule $module, string $client, ?string $organizationId): void
    {
        $given = array_map(strval(...), array_keys(array_filter($userinfo, fn (mixed $value): bool => ! in_array($value, [null, '', false], true))));
        $profile = array_intersect($given, self::PROFILE) !== [] || array_any($given, fn (string $key): bool => str_starts_with($key, self::ZITADEL_USER));
        if (! $profile && array_intersect($given, self::EMAIL) === []) {
            return;
        }
        if ($this->released($module, $organizationId) || (! $profile && ClientPermits::has($client, ClientPermit::LINK_EMAIL))) {
            return;
        }

        throw new TokenRefused('profile_not_released');
    }

    private function released(ConnectedModule $module, ?string $organizationId): bool
    {
        if ($organizationId === null) {
            return false;
        }
        $manifest = $this->register->current($module);

        return $manifest !== null && AccessRole::released($manifest->access, $this->access->published($module, $organizationId), $this->access->roles($organizationId)) !== [];
    }
}
