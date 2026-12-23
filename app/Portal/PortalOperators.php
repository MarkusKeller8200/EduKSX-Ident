<?php

namespace App\Portal;

use App\Audit\OperatorLog;
use App\Models\Account;
use Illuminate\Support\Str;

/**
 * Betreiberpersonen im Portal (#188): nur Konten, die in `ident.portal.operators` mit ihrem Kürzel stehen. Der Eintrag
 * liegt bewusst in der Konfiguration des Servers und nicht in der Datenbank: Niemand kann sich im Portal selbst zur
 * Betreiberperson machen. Doppelte Konten oder Kürzel gelten nicht, sonst könnte eine Person als zwei auftreten.
 */
final class PortalOperators
{
    /** Kürzel der Schritte einer Schule; keine Betreiberperson darf es verwenden. */
    public const SCHOOL = 'portal';

    private const RESERVED = [self::SCHOOL, 'planer', 'platform', OperatorLog::CONFIRMING];

    public static function code(Account $account): ?string
    {
        return self::all()[strtolower((string) $account->id)] ?? null;
    }

    /** @return array<string, string> Konto-ID → Kürzel */
    public static function all(): array
    {
        $pairs = [];
        foreach (explode(',', (string) config('ident.portal.operators', '')) as $entry) {
            $parts = array_map(trim(...), explode(':', $entry, 2));
            if (count($parts) === 2 && preg_match(OperatorLog::PATTERN, $parts[0]) === 1 && Str::isUuid($parts[1]) && ! in_array(strtolower($parts[0]), self::RESERVED, true)) {
                $pairs[] = [strtolower($parts[1]), $parts[0]];
            }
        }
        $accounts = array_count_values(array_column($pairs, 0));
        $codes = array_count_values(array_map(strtolower(...), array_column($pairs, 1)));
        $out = [];
        foreach ($pairs as [$account, $code]) {
            if ($accounts[$account] === 1 && $codes[strtolower($code)] === 1) {
                $out[$account] = $code;
            }
        }

        return $out;
    }
}
