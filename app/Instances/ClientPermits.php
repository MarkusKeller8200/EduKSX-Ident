<?php

namespace App\Instances;

use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\ClientPermit;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Vermerke je Anwendung (#170): einzige Stelle, die sie setzt und entfernt, nur durch den Betrieb und auf Auftrag. Ohne
 * Vermerk gilt immer die strengere Regel. Die E-Mail-Adresse beim Verknüpfen braucht dazu eine zweite Person und bei einer
 * Anwendung mit fester Organisation die Zustimmung der Schule (FA8).
 */
final class ClientPermits
{
    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    public static function has(string $clientId, string $kind): bool
    {
        return ClientPermit::query()->where('client_id', $clientId)->where('kind', $kind)->where('state', ClientPermit::ACTIVE)->exists();
    }

    public function set(string $clientId, string $kind, string $order, string $operator, ?Account $by = null, bool $schoolConsent = false): ClientPermit
    {
        $this->assertKind($kind);
        if (! ConnectedModule::query()->where('oidc_client_id', $clientId)->exists() && ! ModuleInstance::query()->where('oidc_client_id', $clientId)->exists()) {
            $this->refuse('Diese Anwendung führt kein Modul und keine Instanz (ident:module set-client, ident:instance configure --client=…).');
        }
        if ($kind === ClientPermit::LOGIN_ONLY && ClientBindings::forClient($clientId) !== null) {
            $this->refuse('«Nur Anmeldung» gilt nie für eine Anwendung mit fester Organisation (OA4).');
        }

        if ($kind === ClientPermit::LINK_EMAIL) {
            if ($by === null) {
                $this->refuse('Dieser Vermerk braucht eine zweite Person: --by=<Konto> angeben (FA8).');
            }
            if (! $schoolConsent && ClientBindings::forClient($clientId) !== null) {
                $this->refuse('Die Anwendung gehört fest zu einer Schule: nur mit deren Zustimmung und einem Eintrag in ihrem Datenschutzhinweis (--school-consent, FA8).');
            }
        }

        return DB::transaction(function () use ($clientId, $kind, $order, $operator, $by, $schoolConsent): ClientPermit {
            $by === null || ActingAccount::assert($by, 'invalid_client_permit');

            return ClientPermit::query()->firstOrCreate(['client_id' => $clientId, 'kind' => $kind], ['order_reference' => $order, 'operator' => $operator,
                ...($kind === ClientPermit::LINK_EMAIL ? ['state' => ClientPermit::REQUESTED, 'requested_by' => $by?->id, 'requested_operator' => $operator, 'school_consent' => $schoolConsent] : [])]);
        });
    }

    /**
     * Zweite Person: anderes Konto und anderes Kürzel; erst danach wirkt der Vermerk.
     *
     * @return array{requested_by: string, requested_operator: ?string} für das Protokoll
     */
    public function confirm(string $clientId, string $kind, Account $by, string $operator): array
    {
        return DB::transaction(function () use ($clientId, $kind, $by, $operator): array {
            ActingAccount::assert($by, 'invalid_client_permit');
            $permit = ClientPermit::query()->where('client_id', $clientId)->where('kind', $kind)->where('state', ClientPermit::REQUESTED)->lockForUpdate()->first()
                ?? $this->refuse('Für diese Anwendung ist kein Antrag offen.');
            if ($permit->requested_by === null || $permit->created_at < Carbon::now()->subDays(self::REQUEST_DAYS)) {
                $this->refuse('Der Antrag ist verfallen oder das antragstellende Konto gibt es nicht mehr; bitte zurückziehen (withdraw --reason=mistake) und neu stellen.');
            }
            if ($by->id === $permit->requested_by || OperatorLog::same($operator, $permit->requested_operator)) {
                $this->refuse('Bestätigen muss eine zweite Person mit eigenem Konto und eigenem Kürzel (FA8).');
            }
            if (! $permit->school_consent && ClientBindings::forClient($clientId) !== null) {
                $this->refuse('Die Anwendung gehört inzwischen fest zu einer Schule; bitte mit deren Zustimmung neu beantragen (FA8).');
            }
            $request = ['requested_by' => $permit->requested_by, 'requested_operator' => $permit->requested_operator];
            $permit->forceFill(['state' => ClientPermit::ACTIVE, 'operator' => $operator, 'requested_by' => null, 'requested_operator' => null])->save();

            return $request;
        });
    }

    /** Verfallene Anträge löschen (täglich). */
    public function expire(): int
    {
        $expired = 0;
        foreach (ClientPermit::query()->where('state', ClientPermit::REQUESTED)->where('created_at', '<', Carbon::now()->subDays(self::REQUEST_DAYS))->get() as $permit) {
            if (ClientPermit::query()->whereKey($permit->id)->where('state', ClientPermit::REQUESTED)->delete() > 0) {
                OperatorLog::record('planer', 'client_permit.expired', null, ['client_id' => $permit->client_id, 'kind' => $permit->kind]);
                $expired++;
            }
        }

        return $expired;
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
