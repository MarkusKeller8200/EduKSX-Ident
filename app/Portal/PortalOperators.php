<?php

namespace App\Portal;

use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\PortalOperator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Betreiberpersonen im Portal (#188): Konten mit ihrem Kürzel aus `ident.portal.operators` (Server; so beginnen die ersten
 * zwei) und genehmigte Einträge aus dem Portal ({@see OperatorAccess}). Der Server geht vor. Doppelte Konten oder Kürzel
 * gelten nicht, sonst könnte eine Person als zwei auftreten.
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
        $out = self::server();
        [$accounts, $codes] = self::named();
        foreach (PortalOperator::query()->where('state', PortalOperator::ACTIVE)->orderBy('created_at')->get(['account_id', 'code']) as $row) {
            if (! in_array(strtolower($row->account_id), $accounts, true) && ! in_array(strtolower($row->code), $codes, true)) {
                $out[strtolower($row->account_id)] = $row->code;
            }
        }

        return $out;
    }

    /**
     * Wer davon wirklich handeln kann: Konto vorhanden, verknüpft und nicht gesperrt. Zählt, wo es eine zweite Person braucht.
     *
     * @return array<string, string>
     */
    public static function able(): array
    {
        $all = self::all();

        return array_intersect_key($all, array_flip(Account::query()->whereIn('id', array_keys($all))->whereNotNull('subject')
            ->whereNotIn('id', DB::table('account_locks')->select('account_id'))->pluck('id')->map(fn (string $id): string => strtolower($id))->all()));
    }

    /** @return array<string, string> gültige Einträge des Servers */
    public static function server(): array
    {
        $pairs = self::pairs();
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

    /** Kürzel frei wählbar? Form, vergebene Namen und Einträge des Servers, auch ungültige. */
    public static function usable(string $code): bool
    {
        return preg_match(OperatorLog::PATTERN.'D', $code) === 1 && ! in_array(strtolower($code), [...self::RESERVED, ...self::named()[1]], true);
    }

    /** @return array{0: list<string>, 1: list<string>} Konten und Kürzel in Kleinschreibung, die der Server nennt */
    public static function named(): array
    {
        $pairs = self::pairs();

        return [array_column($pairs, 0), array_map(strtolower(...), array_column($pairs, 1))];
    }

    /** @return list<array{0: string, 1: string}> */
    private static function pairs(): array
    {
        $pairs = [];
        foreach (explode(',', (string) config('ident.portal.operators', '')) as $entry) {
            $parts = array_map(trim(...), explode(':', $entry, 2));
            if (count($parts) === 2 && preg_match(OperatorLog::PATTERN, $parts[0]) === 1 && Str::isUuid($parts[1]) && ! in_array(strtolower($parts[0]), self::RESERVED, true)) {
                $pairs[] = [strtolower($parts[1]), $parts[0]];
            }
        }

        return $pairs;
    }
}
