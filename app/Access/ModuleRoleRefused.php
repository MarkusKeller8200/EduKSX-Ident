<?php

namespace App\Access;

use RuntimeException;

/**
 * Ein Schritt der Vergabe im Modul ist nicht möglich (#183). `outcome` ist das Wort für das Modul und seinen Baustein; es
 * verrät nie, woran es liegt (kein Hinweis auf Lernende, Sperren oder Rechte einer Person). Die Meldung ist nur für die
 * Betreiberperson, `cause` für das Sicherheitsprotokoll.
 */
final class ModuleRoleRefused extends RuntimeException
{
    public const NOT_POSSIBLE = 'not_possible';

    public const LIMIT_REACHED = 'limit_reached';

    public const REVIEW_PENDING = 'review_pending';

    public const CHANGED = 'changed';

    public const UNAVAILABLE = 'unavailable';

    /** @param  self::NOT_POSSIBLE|self::LIMIT_REACHED|self::REVIEW_PENDING|self::CHANGED|self::UNAVAILABLE  $outcome */
    public function __construct(public readonly string $outcome, public readonly string $cause, string $message)
    {
        parent::__construct($message);
    }
}
