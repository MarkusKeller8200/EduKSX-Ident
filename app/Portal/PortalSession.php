<?php

namespace App\Portal;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Carbon;

/**
 * Angaben zur Anmeldung am Portal in der Sitzung (#150): nur Konto-ID, Zeitpunkte, ob der Passkey belegt ist, und die
 * eine Organisation der Sitzung (VS6). Die Sitzung liegt verschlüsselt in der Datenbank und ohne IP-Adresse oder Gerät.
 * Vom ID-Token bleibt nur, was das Abmelden braucht; es endet mit der Sitzung.
 */
final class PortalSession
{
    private const KEY = 'portal';

    public function __construct(private readonly Session $session) {}

    /** Neue Anmeldung: neue Sitzungskennung, nichts aus der vorherigen Sitzung bleibt. */
    public function start(string $accountId, bool $passkey, int $authenticatedAt, #[\SensitiveParameter] string $idToken): void
    {
        $this->session->invalidate();
        $this->session->put(self::KEY, ['account' => $accountId, 'passkey' => $passkey, 'factor_at' => $passkey ? $authenticatedAt : null,
            'login_at' => Carbon::now()->getTimestamp(), 'organization' => null, 'id_token' => $idToken]);
    }

    /** Frisch bestätigt (VS5): Konto und Organisation bleiben. */
    public function confirm(int $authenticatedAt): void
    {
        $this->put(['passkey' => true, 'factor_at' => $authenticatedAt]);
        $this->session->regenerate();
    }

    public function accountId(): ?string
    {
        $value = $this->value('account');

        return is_string($value) ? $value : null;
    }

    /** Älter als die Höchstdauer (KONZEPT-ANMELDUNG §3)? Den Leerlauf begrenzt die Sitzung selbst. */
    public function outlived(): bool
    {
        return Carbon::now()->getTimestamp() - (int) $this->value('login_at') > (int) config('ident.portal.session_max', 43200);
    }

    public function passkey(): bool
    {
        return $this->value('passkey') === true;
    }

    /** Bis wann ändernde Schritte ohne neue Bestätigung gehen; null = jetzt schon nicht. */
    public function freshUntil(): ?int
    {
        $at = $this->value('factor_at');
        if (! $this->passkey() || ! is_int($at)) {
            return null;
        }
        $until = $at + (int) config('ident.portal.factor_max_age', 600);

        return $until > Carbon::now()->getTimestamp() ? $until : null;
    }

    public function organizationId(): ?string
    {
        $value = $this->value('organization');

        return is_string($value) ? $value : null;
    }

    public function chooseOrganization(string $organizationId): void
    {
        $this->put(['organization' => $organizationId]);
    }

    public function idToken(): ?string
    {
        $value = $this->value('id_token');

        return is_string($value) ? $value : null;
    }

    public function end(): void
    {
        $this->session->invalidate();
    }

    private function value(string $key): mixed
    {
        $data = $this->session->get(self::KEY);

        return is_array($data) ? ($data[$key] ?? null) : null;
    }

    /** @param  array<string, mixed>  $values */
    private function put(array $values): void
    {
        $this->session->put(self::KEY, [...(array) $this->session->get(self::KEY, []), ...$values]);
    }
}
