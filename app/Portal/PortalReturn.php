<?php

namespace App\Portal;

use Illuminate\Contracts\Session\Session;

/**
 * Wohin es nach der Anmeldung weitergeht (#37, UT14): nur zu festen Seiten, nie an eine Adresse aus der Anfrage. Die
 * Kennung der Übergabe überdauert die neue Sitzung der Anmeldung; sie gibt kein Recht und gilt höchstens 10 Minuten.
 */
final class PortalReturn
{
    public const TARGETS = ['bestaetigen' => 'portal.transition.confirm', 'einloesen' => 'portal.transition.redeem', 'uebernehmen' => 'portal.takeover.confirm'];

    private const TARGET = 'portal_target';

    private const TRANSFER = 'portal_transfer';

    public static function aim(Session $session, mixed $target): void
    {
        if (is_string($target) && isset(self::TARGETS[$target])) {
            $session->put(self::TARGET, $target);
        }
    }

    public static function remember(Session $session, string $transferId): void
    {
        $session->put(self::TRANSFER, $transferId);
    }

    public static function transfer(Session $session): ?string
    {
        $value = $session->get(self::TRANSFER);

        return is_string($value) ? $value : null;
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::TRANSFER);
    }

    /**
     * Neue Sitzung beginnen und die gemerkte Übergabe mitnehmen.
     *
     * @param  callable(): void  $start
     * @return string Route, zu der es weitergeht
     */
    public static function carry(Session $session, callable $start): string
    {
        [$target, $transfer] = [$session->get(self::TARGET), self::transfer($session)];
        $start();
        if ($transfer !== null) {
            self::remember($session, $transfer);
        }

        return is_string($target) ? self::TARGETS[$target] ?? 'portal.home' : 'portal.home';
    }
}
