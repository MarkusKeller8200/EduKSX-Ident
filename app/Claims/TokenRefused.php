<?php

namespace App\Claims;

use RuntimeException;

/**
 * Ident stellt kein Token aus (#162, KONZEPT-ANMELDUNG §4b OA4). `reason` steht nur im Sicherheitsprotokoll, nie in der
 * Antwort: Die Meldung an die Person lautet immer gleich (OA8).
 */
final class TokenRefused extends RuntimeException
{
    public const MESSAGE = 'Die Anmeldung ist mit diesem Konto nicht möglich. Bitte wenden Sie sich an die zuständige Stelle dieser Installation.';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGE);
    }
}
