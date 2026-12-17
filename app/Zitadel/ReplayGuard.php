<?php

namespace App\Zitadel;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wiederholschutz für signierte Rückrufe (#54, API-Standard B7): Eine gültige Signatur gilt genau einmal. Gemerkt wird
 * nur ein Prüfwert (SHA-256 über Ziel, Zeitstempel und Signatur), solange die Signatur noch als frisch gälte; danach
 * weist sie schon die Altersprüfung ab. Der Primärschlüssel entscheidet bei gleichzeitigen Aufrufen.
 */
final class ReplayGuard
{
    public function __construct(private readonly int $maxAge = 300) {}

    /** true = erster Aufruf mit dieser Signatur; false = Wiederholung. */
    public function remember(string $target, string $signature): bool
    {
        $now = Carbon::now();
        // Aufräumen: abgelaufene Einträge bei jedem Aufruf entfernen (Index auf expires_at)
        DB::table('signed_callbacks')->where('expires_at', '<', $now)->delete();

        return DB::table('signed_callbacks')->insertOrIgnore([
            'fingerprint' => hash('sha256', $target."\n".$signature),
            'target' => $target,
            // Zeitstempel dürfen bis maxAge in der Zukunft liegen: so lange bliebe die Signatur gültig
            'expires_at' => $now->copy()->addSeconds(2 * $this->maxAge + 60),
        ]) === 1;
    }
}
