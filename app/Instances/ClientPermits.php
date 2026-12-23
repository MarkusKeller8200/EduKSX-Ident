<?php

namespace App\Instances;

use App\Models\ClientPermit;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;

/**
 * Vermerke je Anwendung (#170): einzige Stelle, die sie setzt und entfernt, nur durch den Betrieb und auf Auftrag. Ohne
 * Vermerk gilt immer die strengere Regel.
 */
final class ClientPermits
{
    public static function has(string $clientId, string $kind): bool
    {
        return ClientPermit::query()->where('client_id', $clientId)->where('kind', $kind)->exists();
    }

    public function set(string $clientId, string $kind, string $order, string $operator): ClientPermit
    {
        $this->assertKind($kind);
        if (! ConnectedModule::query()->where('oidc_client_id', $clientId)->exists() && ! ModuleInstance::query()->where('oidc_client_id', $clientId)->exists()) {
            $this->refuse('Diese Anwendung führt kein Modul und keine Instanz (ident:module set-client, ident:instance configure --client=…).');
        }
        if ($kind === ClientPermit::LOGIN_ONLY && ClientBindings::forClient($clientId) !== null) {
            $this->refuse('«Nur Anmeldung» gilt nie für eine Anwendung mit fester Organisation (OA4).');
        }

        return ClientPermit::query()->firstOrCreate(['client_id' => $clientId, 'kind' => $kind], ['order_reference' => $order, 'operator' => $operator]);
    }

    /** false, wenn es den Vermerk nicht gab. */
    public function remove(string $clientId, string $kind): bool
    {
        $this->assertKind($kind);

        return ClientPermit::query()->where('client_id', $clientId)->where('kind', $kind)->delete() > 0;
    }

    private function assertKind(string $kind): void
    {
        if (! in_array($kind, ClientPermit::KINDS, true)) {
            $this->refuse('Vermerk unbekannt: '.implode(', ', ClientPermit::KINDS).'.');
        }
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_client_permit', $message);
    }
}
