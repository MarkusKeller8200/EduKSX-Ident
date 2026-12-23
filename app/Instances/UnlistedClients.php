<?php

namespace App\Instances;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Anwendungen ohne Eintrag im Modulverzeichnis (#174, KONZEPT-ANMELDUNG §4b OA10): kein Token. Der Betrieb sieht je Tag nur
 * die Kennung der Anwendung und die Anzahl Anfragen, nie eine Uhrzeit, eine Geräteadresse oder eine Person.
 */
final class UnlistedClients
{
    /** Anfrage ohne Kennung der Anwendung. */
    public const UNKNOWN = '(ohne Kennung)';

    /** Ab dieser fertigen Version gilt «nur melden» nicht mehr. */
    private const ENFORCED_FROM = '0.4.0';

    /** Abweisen? «Nur melden» gibt es allein in den Vorabversionen vor 0.4.0, für test. */
    public static function refuses(): bool
    {
        $version = (string) config('ident.version');

        return config('ident.unlisted_clients') !== 'report' || $version === '' || version_compare($version, self::ENFORCED_FROM, '>=');
    }

    /** Zählen darf eine Anmeldung nie verhindern oder verzögern: Fehler nur melden. */
    public static function count(?string $clientId): void
    {
        try {
            DB::table('unlisted_client_requests')->upsert(
                [['client_id' => $clientId === null ? self::UNKNOWN : mb_substr($clientId, 0, 255), 'day' => Carbon::now()->toDateString(), 'requests' => 1]],
                ['client_id', 'day'], ['requests' => DB::raw('"unlisted_client_requests"."requests" + 1')]);
        } catch (Throwable $e) {
            Log::error('ident.clients.count_failed', ['exception' => $e::class]);
        }
    }

    /** Zahlen nach der Frist des Sicherheitsprotokolls löschen. */
    public static function prune(): int
    {
        return DB::table('unlisted_client_requests')->where('day', '<', Carbon::now()->subDays(max(1, (int) config('eduksx.security_log.retention_days', 365)))->toDateString())->delete();
    }
}
