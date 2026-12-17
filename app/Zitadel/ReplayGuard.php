<?php

namespace App\Zitadel;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wiederholschutz für signierte Rückrufe (#54, API-Standard B7): Eine gültige Signatur gilt genau einmal. Gemerkt wird
 * nur ein Prüfwert (SHA-256 über Ziel, Zeitstempel und Signaturwert, wie sie geprüft wurden), solange die Signatur noch als frisch gälte; danach
 * weist sie schon die Altersprüfung ab. Der Primärschlüssel entscheidet bei gleichzeitigen Aufrufen.
 */
final class ReplayGuard
{
    public function __construct(private readonly int $maxAge = 300) {}

    /** true = erster Aufruf mit dieser Signatur; false = Wiederholung. */
    public function remember(string $target, string $signature): bool
    {
        $now = Carbon::now();
        // Aufräumen: abgelaufene Einträge bei jedem Aufruf entfernen (Index auf expires_at). Scheitert es, etwa weil
        // zwei Aufrufe gleichzeitig aufräumen, bleibt der Aufruf gültig; der nächste räumt auf.
        try {
            DB::table('signed_callbacks')->where('expires_at', '<', $now)->delete();
        } catch (QueryException) {
            // bewusst leer
        }

        return DB::table('signed_callbacks')->insertOrIgnore([
            'fingerprint' => $this->fingerprint($target, $signature),
            'target' => $target,
            // Zeitstempel dürfen bis maxAge in der Zukunft liegen: so lange bliebe die Signatur gültig
            'expires_at' => $now->copy()->addSeconds(2 * $this->maxAge + 60),
        ]) === 1;
    }

    /** Nimmt den Eintrag zurück, wenn der Aufruf nichts bewirkt hat (Fehler beim Verarbeiten): Zitadel darf neu zustellen. */
    public function forget(string $target, string $signature): void
    {
        DB::table('signed_callbacks')->where('fingerprint', $this->fingerprint($target, $signature))->delete();
    }

    private function fingerprint(string $target, string $signature): string
    {
        return hash('sha256', $target."\n".$signature);
    }
}
