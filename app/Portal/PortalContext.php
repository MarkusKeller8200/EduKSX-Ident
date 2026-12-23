<?php

namespace App\Portal;

use App\Models\Account;
use App\Models\Organization;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Str;

/**
 * Wer handelt in dieser Anfrage, für welche Organisation und mit welchen Rechten (#150)? Gesetzt von der Middleware,
 * gültig für genau eine Anfrage. Jeder Schritt und jeder abgewiesene Versuch geht über {@see record()} ins
 * Sicherheitsprotokoll (VS11): handelndes Konto, Organisation, Art und Ergebnis, nie Namen oder Adressen.
 */
final class PortalContext
{
    private ?Account $account = null;

    private ?Organization $organization = null;

    /** @var list<string> */
    private array $rights = [];

    private ?string $operator = null;

    private bool $operating = false;

    /** Neue Anfrage: nichts aus einer früheren bleibt stehen, auch wenn der Prozess weiterläuft. */
    public function reset(): void
    {
        [$this->account, $this->organization, $this->rights, $this->operator, $this->operating] = [null, null, [], null, false];
    }

    public function identify(Account $account): void
    {
        $this->account = $account;
        $this->operator = PortalOperators::code($account);
    }

    /** @param  list<string>  $rights */
    public function enter(Organization $organization, array $rights): void
    {
        $this->organization = $organization;
        $this->rights = $rights;
    }

    /** Betreiberbereich: Die Schule der Sitzung zählt hier nicht, sonst stünden Schritte des Betriebs bei ihr. */
    public function operate(): void
    {
        $this->operatorCode();
        $this->operating = true;
        $this->organization = null;
        $this->rights = [];
    }

    public function known(): bool
    {
        return $this->account !== null;
    }

    public function account(): Account
    {
        return $this->account ?? throw new ProblemException(401, 'portal_login_required', 'Bitte zuerst anmelden.');
    }

    public function organization(): Organization
    {
        return $this->organization ?? throw new ProblemException(403, 'portal_no_organization', 'Bitte zuerst eine Schule wählen.');
    }

    public function inSchool(): bool
    {
        return $this->organization !== null;
    }

    public function organizationId(): string
    {
        return (string) $this->organization()->id;
    }

    /** @return list<string> */
    public function rights(): array
    {
        return $this->rights;
    }

    public function can(string $right): bool
    {
        return in_array($right, $this->rights, true);
    }

    /** Kürzel der Betreiberperson, sonst null. */
    public function operator(): ?string
    {
        return $this->operator;
    }

    public function operatorCode(): string
    {
        return $this->operator ?? throw new ProblemException(403, 'portal_not_operator', 'Dieser Bereich ist dem Betrieb vorbehalten.');
    }

    /** Referenz eines Schritts der Schule im Portal: ohne schriftlichen Auftrag, dafür eindeutig. */
    public static function reference(): string
    {
        return 'portal/'.strtolower((string) Str::ulid());
    }

    /**
     * @param  array{type: string, id: string}|null  $target
     * @param  array<string, mixed>  $details  nur IDs, Schlüssel und Zahlen
     */
    public function record(string $step, ?array $target = null, array $details = [], string $result = 'ok'): void
    {
        $type = $this->operating ? 'operator' : ($this->organization === null ? 'person' : 'admin');
        SecurityLog::step("ident.portal.{$step}", $target, $result, $this->organization?->id, $details,
            $this->operating ? 'Betreiber '.$this->operatorCode() : null, $this->account === null ? null : new Actor($type, (string) $this->account->id));
    }

    /**
     * Schritt des Betriebs im Bereich einer Schule: steht im Protokoll dieser Schule (VS12).
     *
     * @param  array<string, mixed>  $details
     */
    public function recordOperator(string $step, ?string $organizationId, array $details = []): void
    {
        SecurityLog::record("ident.{$step}", $organizationId, $details, 'Betreiber '.$this->operatorCode(), new Actor('operator', (string) $this->account()->id));
    }
}
