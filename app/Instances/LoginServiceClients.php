<?php

namespace App\Instances;

use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\LoginServiceClient;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Abschliessende Liste der Anwendungen des Anmeldedienstes (#174, KONZEPT-ANMELDUNG §4b OA10): Nur sie erhalten ohne Eintrag
 * im Modulverzeichnis ein Token, nie mit Organisationen oder Rollen. Aufnehmen und Entfernen brauchen eine zweite Person.
 */
final class LoginServiceClients
{
    public const CLIENT = '/^[A-Za-z0-9@._-]{1,255}$/D';

    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    public static function has(string $clientId): bool
    {
        return LoginServiceClient::query()->where('client_id', $clientId)->whereIn('state', LoginServiceClient::EFFECTIVE)->exists();
    }

    /** Steht die Anwendung auf der Liste oder ist ihre Aufnahme beantragt? Dann darf kein Modul sie führen. */
    public static function reserved(string $clientId): bool
    {
        return LoginServiceClient::query()->where('client_id', $clientId)->exists();
    }

    public function request(string $clientId, string $label, string $purpose, Account $by, string $order, string $operator): LoginServiceClient
    {
        if (preg_match(self::CLIENT, $clientId) !== 1) {
            $this->refuse('Client-ID fehlt oder ist ungültig.');
        }
        foreach (['Bezeichnung' => [$label, 100], 'Zweck' => [$purpose, 200]] as $field => [$value, $max]) {
            if (trim($value) === '' || mb_strlen($value) > $max || preg_match('/[\p{C}@]/u', $value) !== 0) {
                $this->refuse("{$field} fehlt oder ist ungültig (1–{$max} Zeichen, keine Namen und Adressen).");
            }
        }

        try {
            return DB::transaction(function () use ($clientId, $label, $purpose, $by, $order, $operator): LoginServiceClient {
                ActingAccount::assert($by, 'invalid_login_client');
                $this->assertNoModule($clientId);
                if (LoginServiceClient::query()->where('client_id', $clientId)->lockForUpdate()->exists()) {
                    $this->refuse('Diese Anwendung steht schon auf der Liste oder ist beantragt.');
                }

                return LoginServiceClient::query()->create(['client_id' => $clientId, 'label' => trim($label), 'purpose' => trim($purpose),
                    'state' => LoginServiceClient::REQUESTED, 'requested_by' => $by->id, 'requested_operator' => $operator,
                    'requested_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->refuse('Diese Anwendung ist eben von einer anderen Person beantragt worden.');
        }
    }

    public function requestRemoval(string $clientId, Account $by, string $operator): void
    {
        DB::transaction(function () use ($clientId, $by, $operator): void {
            ActingAccount::assert($by, 'invalid_login_client');
            $entry = $this->locked($clientId);
            if ($entry->state !== LoginServiceClient::ACTIVE) {
                $this->refuse('Für diese Anwendung ist schon ein Antrag offen.');
            }
            $entry->forceFill(['state' => LoginServiceClient::REMOVAL, 'requested_by' => $by->id, 'requested_operator' => $operator,
                'requested_at' => Carbon::now()])->save();
        });
    }

    /**
     * Zweite Person: anderes Konto und anderes Kürzel.
     *
     * @return bool true = aufgenommen, false = entfernt
     */
    public function confirm(string $clientId, Account $by, string $order, string $operator): bool
    {
        return DB::transaction(function () use ($clientId, $by, $order, $operator): bool {
            ActingAccount::assert($by, 'invalid_login_client');
            $entry = $this->locked($clientId);
            if ($entry->state === LoginServiceClient::ACTIVE) {
                $this->refuse('Für diese Anwendung ist kein Antrag offen.');
            }
            if ($entry->requested_by === null || $entry->requested_at === null || $entry->requested_at < Carbon::now()->subDays(self::REQUEST_DAYS)) {
                $this->refuse('Der Antrag ist verfallen oder das antragstellende Konto gibt es nicht mehr; bitte ablehnen (reject) und neu stellen.');
            }
            if ($by->id === $entry->requested_by || OperatorLog::same($operator, $entry->requested_operator)) {
                $this->refuse('Bestätigen muss eine zweite Person mit eigenem Konto und eigenem Kürzel (OA10).');
            }
            if ($entry->state === LoginServiceClient::REMOVAL) {
                $entry->delete();

                return false;
            }
            $this->assertNoModule($clientId);
            $entry->forceFill(['state' => LoginServiceClient::ACTIVE, 'order_reference' => $order, 'operator' => $operator, ...self::CLOSED])->save();

            return true;
        });
    }

    /** Offenen Antrag ablehnen oder zurückziehen: Eine beantragte Aufnahme fällt weg, ein bestehender Eintrag bleibt. */
    public function reject(string $clientId): void
    {
        DB::transaction(function () use ($clientId): void {
            $entry = $this->locked($clientId);
            if ($entry->state === LoginServiceClient::ACTIVE) {
                $this->refuse('Für diese Anwendung ist kein Antrag offen.');
            }
            $this->close($entry);
        });
    }

    /** Verfallene Anträge schliessen (täglich). */
    public function expire(): int
    {
        $expired = 0;
        $ids = LoginServiceClient::query()->where('state', '!=', LoginServiceClient::ACTIVE)->where('requested_at', '<', Carbon::now()->subDays(self::REQUEST_DAYS))->pluck('id');
        foreach ($ids as $id) {
            $expired += DB::transaction(function () use ($id): int {
                $entry = LoginServiceClient::query()->whereKey($id)->lockForUpdate()->first();
                if ($entry === null || $entry->state === LoginServiceClient::ACTIVE || $entry->requested_at >= Carbon::now()->subDays(self::REQUEST_DAYS)) {
                    return 0;
                }
                OperatorLog::record('planer', 'login_client.expired', null, ['client_id' => $entry->client_id, 'state' => $entry->state]);
                $this->close($entry);

                return 1;
            });
        }

        return $expired;
    }

    /** Einträge, die zugleich ein Modul führt (gleichzeitige Änderung, altes Release beim Ausrollen): Das Modul gilt, der Eintrag muss weg. */
    public function listedModules(): int
    {
        return LoginServiceClient::query()->where(fn ($q) => $q->whereIn('client_id', ConnectedModule::query()->whereNotNull('oidc_client_id')->select('oidc_client_id'))
            ->orWhereIn('client_id', ModuleInstance::query()->whereNotNull('oidc_client_id')->select('oidc_client_id')))->count();
    }

    private const CLOSED = ['requested_by' => null, 'requested_operator' => null, 'requested_at' => null];

    private function close(LoginServiceClient $entry): void
    {
        $entry->state === LoginServiceClient::REQUESTED ? $entry->delete()
            : $entry->forceFill(['state' => LoginServiceClient::ACTIVE, ...self::CLOSED])->save();
    }

    private function locked(string $clientId): LoginServiceClient
    {
        return LoginServiceClient::query()->where('client_id', $clientId)->lockForUpdate()->first()
            ?? $this->refuse('Diese Anwendung steht nicht auf der Liste.');
    }

    /** Ein Modul steht nie auf der Liste (OA10). */
    private function assertNoModule(string $clientId): void
    {
        if (ConnectedModule::query()->where('oidc_client_id', $clientId)->exists() || ModuleInstance::query()->where('oidc_client_id', $clientId)->exists()
            || ClientBindings::forClient($clientId) !== null) {
            $this->refuse('Diese Anwendung führt ein Modul oder eine Instanz; auf die Liste gehören nur Anwendungen des Anmeldedienstes selbst.');
        }
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_login_client', $message);
    }
}
