<?php

namespace App\Console\Commands;

use App\Accounts\RegisterGuard;
use App\Audit\OperatorLog;

/**
 * Betreiberkennung für ändernde Befehle (#77): `--operator=<Kürzel>` oder `IDENT_OPERATOR`. Ohne Kennung bricht der
 * Befehl ab, damit jede Änderung einer Person zugeordnet werden kann.
 */
trait RequiresOperator
{
    private ?string $operatorId = null;

    /** Kürzel der Betreiberperson oder null (Meldung ist ausgegeben). */
    private function operator(): ?string
    {
        $value = $this->option('operator');
        $value = is_string($value) && $value !== '' ? $value : config('ident.operator');
        if (! is_string($value) || preg_match(OperatorLog::PATTERN, $value) !== 1 || OperatorLog::same($value, OperatorLog::CONFIRMING)) {
            $this->error('Betreiberkennung fehlt oder ist ungültig: --operator=<Kürzel> oder IDENT_OPERATOR (2–40 Zeichen, A–Z, 0–9, . _ -).');

            return null;
        }

        // Löschregister nicht angewendet (#84, M1): keine Betreiberarbeit an womöglich wiederbelebten Personen
        if (! $this instanceof ManageDeletionRegister && ! app(RegisterGuard::class)->applied()) {
            $this->error('Löschregister nicht angewendet: zuerst php artisan ident:deletion-register status/apply (BETRIEB.md §10).');

            return null;
        }

        return $this->operatorId = $value;
    }

    /** @param  array<string, mixed>  $details */
    private function audit(string $action, ?string $organizationId = null, array $details = []): void
    {
        OperatorLog::record((string) $this->operatorId, $action, $organizationId, $details);
    }
}
