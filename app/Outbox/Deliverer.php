<?php

namespace App\Outbox;

use App\Accounts\RegisterGuard;
use App\Models\EventDelivery;
use App\Modules\ModuleRejected;
use App\Modules\UrlGuard;
use EduKSX\Core\Events\Signer;
use EduKSX\Core\Logging\TraceContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Zustellung an das Webhook-Ziel eines Moduls (#9, SP6): signiert mit `EduKSX-Signature` (beim Schlüsselwechsel mit
 * beiden Schlüsseln), über den SSRF-Schutz und ohne Weiterleitungen. 2xx = zugestellt; sonst nächster Versuch mit
 * wachsendem Abstand, nach dem letzten «fehlgeschlagen» mit Meldung. Protokolle nur mit IDs, Art und Modulschlüssel.
 * Ein Versuch wird unter Sperre beansprucht (Zähler `attempts`), so stellt ein doppelt eingereihter Auftrag nicht
 * doppelt zu; unerwartete Fehler zählen als Fehlversuch.
 */
final class Deliverer
{
    public function __construct(private readonly UrlGuard $guard, private readonly RegisterGuard $register) {}

    /** Frist, bis ein eingereihter oder laufender Versuch als verloren gilt (Zeitlimit plus Reserve). */
    public static function leaseUntil(): Carbon
    {
        return Carbon::now()->addSeconds((int) config('ident.events.timeout', 10) + 110);
    }

    public function deliver(EventDelivery $delivery, int $attempt): EventDelivery
    {
        // Löschregister nicht angewendet (#84, M1): nichts zustellen; «deliver-due» holt es nach dem Anwenden nach
        if (! $this->register->applied()) {
            return $delivery;
        }
        $claimed = DB::transaction(function () use ($delivery, $attempt) {
            $current = EventDelivery::query()->lockForUpdate()->find($delivery->id);
            if ($current === null || $current->status !== EventDelivery::PENDING || $current->attempts !== $attempt) {
                return null;   // schon zugestellt, aufgegeben oder von einem anderen Auftrag übernommen
            }
            $current->update(['attempts' => $attempt + 1, 'next_attempt_at' => self::leaseUntil()]);

            return $current;
        });
        if ($claimed === null) {
            return $delivery->refresh();
        }
        try {
            return $this->send($claimed);
        } catch (Throwable $e) {
            report($e);

            return $this->fail($claimed, null, 'internal_error');
        }
    }

    private function send(EventDelivery $delivery): EventDelivery
    {
        $module = $delivery->module;
        $event = $delivery->event;
        if (! $module->active || $module->webhook_url === null) {
            return $this->fail($delivery, null, 'module_inactive', final: true);
        }
        try {
            $target = $this->guard->check($module->webhook_url);
            $response = Http::timeout((int) config('ident.events.timeout', 10))
                ->withoutRedirecting()
                ->withOptions(UrlGuard::httpOptions($target))
                ->withHeaders([...TraceContext::headers(), Signer::HEADER => Signer::header($event->payload, $module->signingKeys())])
                ->withBody($event->payload, 'application/cloudevents+json; charset=utf-8')
                ->post($target['url']);
        } catch (ModuleRejected) {
            return $this->fail($delivery, null, 'address_rejected');
        } catch (ConnectionException) {
            return $this->fail($delivery, null, 'connection_failed');
        }
        if (! $response->successful()) {
            return $this->fail($delivery, $response->status(), 'http_'.$response->status());
        }
        $delivery->update(['status' => EventDelivery::DELIVERED,
            'last_status' => $response->status(), 'last_error' => null, 'delivered_at' => Carbon::now(), 'next_attempt_at' => null]);
        Log::info('ident.events.delivered', ['event_id' => $event->id, 'type' => $event->type, 'module' => $module->module_key]);

        return $delivery;
    }

    private function fail(EventDelivery $delivery, ?int $status, string $error, bool $final = false): EventDelivery
    {
        /** @var list<int> $delays */
        $delays = array_values(array_map('intval', (array) config('ident.events.retry_delays', [])));
        $attempts = $delivery->attempts;   // beim Beanspruchen schon gezählt
        $final = $final || $attempts > count($delays);
        $delivery->update([
            'status' => $final ? EventDelivery::FAILED : EventDelivery::PENDING,
            'last_status' => $status,
            'last_error' => $error,
            'next_attempt_at' => $final ? null : Carbon::now()->addSeconds($delays[$attempts - 1]),
        ]);
        $context = ['event_id' => $delivery->event_id, 'type' => $delivery->event->type, 'module' => $delivery->module->module_key,
            'attempts' => $attempts, 'error' => $error];
        $final ? Log::error('ident.events.failed', $context) : Log::warning('ident.events.retry', $context);

        return $delivery;
    }
}
