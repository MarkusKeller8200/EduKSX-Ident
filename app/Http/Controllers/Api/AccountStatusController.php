<?php

namespace App\Http\Controllers\Api;

use App\Accounts\AccountStatus;
use App\Accounts\RegisterGuard;
use App\Http\Middleware\AuthenticateInstance;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Bestandsabgleich (#92, KONZEPT-BESTANDSABGLEICH §4.1): `POST /api/v1/accounts/status`. Ein Modul fragt mit dem
 * Dienst-Token seiner Instanz (#91, Scope `ident:accounts.status`) nach dem Stand der Konten, die es aus Ident führt.
 * Schemas: EduKSX-Architektur `spec/v2/account-status-request.schema.json` und `account-status.schema.json`.
 *
 * Reihenfolge (R1): Token → Scope → Instanz (Middleware) → Schalter (503) → Grösse (413) → Form (422) → Begrenzung
 * (429). Je Instanz gilt genau eine Form (#169, BA17): alle Einträge mit oder alle ohne Organisation. Fehler nennen nie Werte aus der Anfrage (BA11). Der Inhalt wird weder gespeichert noch protokolliert; das
 * Protokoll trägt nur Instanz, Anzahl Paare und Anzahl je Status (Q8, R6).
 */
final class AccountStatusController
{
    public const MAX_BYTES = 262144;

    public const MAX_PAIRS = 500;

    public function __invoke(Request $request, AccountStatus $status): JsonResponse
    {
        $instance = AuthenticateInstance::of($request);
        if (! (bool) config('ident.accounts_status.enabled', false)) {
            $this->reject($instance, 503, 'service_unavailable', 'Der Bestandsabgleich ist nicht eingeschaltet.');
        }
        if (strlen((string) $request->getContent()) > self::MAX_BYTES) {
            $this->reject($instance, 413, 'payload_too_large', 'Die Anfrage ist zu gross.');
        }
        $pairs = $this->pairs($request, $instance);
        $this->limit($instance, count($pairs), $status);

        $accounts = $status->resolve($instance, (string) config('ident.issuer'), $pairs);
        $counts = array_fill_keys([AccountStatus::ACTIVE, AccountStatus::UNASSIGNED, AccountStatus::REMOVED, AccountStatus::UNKNOWN], 0);
        foreach ($accounts as $account) {
            $counts[$account['status']]++;
        }
        Log::info('ident.accounts_status', ['instance' => $instance->id, 'pairs' => count($pairs)] + $counts);
        $this->watchUnknown($instance, count($pairs), $counts[AccountStatus::UNKNOWN]);

        return new JsonResponse([
            'issuer' => (string) config('ident.issuer'),
            'state_id' => RegisterGuard::stateId(),
            'generated_at' => Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'accounts' => $accounts,
        ], 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Anfrage prüfen wie im Schema; bei jedem Fehler dieselbe allgemeine Meldung ohne Werte (R1, BA11).
     *
     * @return list<array{subject: string, organization_id?: string}>
     */
    private function pairs(Request $request, ModuleInstance $instance): array
    {
        if (! $request->isJson()) {
            $this->invalid($instance);
        }
        $body = json_decode((string) $request->getContent(), true, 5);
        if (! is_array($body) || array_is_list($body) || array_diff(array_keys($body), ['issuer', 'accounts']) !== []
            || ($body['issuer'] ?? null) !== (string) config('ident.issuer')
            || ! is_array($body['accounts'] ?? null) || ! array_is_list($body['accounts'])
            || count($body['accounts']) < 1 || count($body['accounts']) > self::MAX_PAIRS) {
            $this->invalid($instance);
        }
        $pairs = [];
        $seen = [];
        $forms = [];
        foreach ($body['accounts'] as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['subject', 'organization_id']) !== [] || ! is_string($item['subject'] ?? null)) {
                $this->invalid($instance);
            }
            $subject = $item['subject'];
            $form = array_key_exists('organization_id', $item) ? ModuleInstance::FORM_ORGANIZATION : ModuleInstance::FORM_ACCOUNT;
            $org = $item['organization_id'] ?? null;
            if (mb_strlen($subject) > 255 || preg_match('/^[^@\s]+$/Du', $subject) !== 1
                || ($form === ModuleInstance::FORM_ORGANIZATION && (! is_string($org) || ! Str::isUuid($org)))) {
                $this->invalid($instance);
            }
            // uniqueItems wie im Schema: genau derselbe Eintrag nur einmal; ein Subjekt nie in beiden Formen (BA17)
            $key = $subject."\n".$org;
            if (isset($seen[$key]) || ($forms[$subject] ?? $form) !== $form) {
                $this->invalid($instance);
            }
            $seen[$key] = true;
            $forms[$subject] = $form;
            $pairs[] = is_string($org) ? ['subject' => $subject, 'organization_id' => $org] : ['subject' => $subject];
        }
        if (array_diff($forms, [$instance->account_form]) !== []) {
            $this->reject($instance, 422, 'account_form_not_allowed', 'Für diese Instanz ist die andere Form der Abfrage hinterlegt.');
        }

        return $pairs;
    }

    /**
     * Mengenbegrenzung je Instanz und Stunde (Q6, R4): Aufrufe höchstens `max(10, 2 × ⌈Bestand / 500⌉)`, Paare höchstens
     * `max(500, 2 × Bestand)`; Bestand = bestätigte Zugehörigkeiten in den Organisationen der Instanz.
     */
    private function limit(ModuleInstance $instance, int $pairs, AccountStatus $status): void
    {
        $inventory = $status->inventory($instance);
        $maxCalls = max(10, 2 * (int) ceil($inventory / self::MAX_PAIRS));
        $maxPairs = max(self::MAX_PAIRS, 2 * $inventory);
        $calls = "ident-accounts-status-calls:{$instance->id}";
        $sum = "ident-accounts-status-pairs:{$instance->id}";
        // zuerst zählen, dann vergleichen: auch gleichzeitige Aufrufe überschreiten die Grenze nicht
        $callCount = RateLimiter::increment($calls, 3600);
        $pairCount = RateLimiter::increment($sum, 3600, $pairs);
        if ($callCount > $maxCalls || $pairCount > $maxPairs) {
            RateLimiter::decrement($calls, 3600);
            RateLimiter::decrement($sum, 3600, $pairs);
            $retry = max(RateLimiter::availableIn($calls), RateLimiter::availableIn($sum), 1);
            $this->reject($instance, 429, 'too_many_requests', 'Zu viele Abfragen; später erneut versuchen.', ['Retry-After' => (string) $retry]);
        }
    }

    /**
     * Viele unbekannte Subjekte deuten auf Durchprobieren hin (A5, Q7, R5): je Aufruf und über 24 Stunden je Instanz;
     * Warnung nur mit Zahlen.
     */
    private function watchUnknown(ModuleInstance $instance, int $pairs, int $unknown): void
    {
        $minimum = (int) config('ident.accounts_status.unknown_min', 5);
        $ratio = (float) config('ident.accounts_status.unknown_ratio', 0.1);
        if ($unknown > $minimum && $unknown > $ratio * $pairs) {
            Log::warning('ident.accounts_status.unknown_high', ['instance' => $instance->id, 'pairs' => $pairs, 'unknown' => $unknown]);
        }
        $totalKey = "ident-accounts-status-24h-pairs:{$instance->id}";
        $unknownKey = "ident-accounts-status-24h-unknown:{$instance->id}";
        $total = RateLimiter::increment($totalKey, 86400, $pairs);
        $unknown24 = $unknown > 0 ? RateLimiter::increment($unknownKey, 86400, $unknown) : RateLimiter::attempts($unknownKey);
        $minimum24 = (int) config('ident.accounts_status.unknown_min_24h', 50);
        if ($unknown24 > $minimum24 && $unknown24 > $ratio * $total
            && Cache::add("ident-accounts-status-24h-warned:{$instance->id}", true, 3600)) {
            Log::warning('ident.accounts_status.unknown_high_24h', ['instance' => $instance->id, 'pairs' => $total, 'unknown' => $unknown24]);
        }
    }

    private function invalid(ModuleInstance $instance): never
    {
        $this->reject($instance, 422, 'validation_failed', 'Die Anfrage entspricht nicht dem Schema.');
    }

    /** @param  array<string, string>  $headers */
    private function reject(ModuleInstance $instance, int $status, string $code, string $detail, array $headers = []): never
    {
        Log::notice('ident.accounts_status.rejected', ['instance' => $instance->id, 'status' => $status]);

        throw ProblemException::common($status, $code, $detail, $headers + ['Cache-Control' => 'no-store']);
    }
}
