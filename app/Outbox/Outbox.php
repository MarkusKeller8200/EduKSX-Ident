<?php

namespace App\Outbox;

use App\Models\ConnectedModule;
use App\Models\EventDelivery;
use App\Models\OutboxEvent;
use EduKSX\Core\Events\CloudEvent;
use EduKSX\Core\Logging\TraceContext;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Facades\DB;

/**
 * Ausgangswarteschlange der S4-Ereignisse (#9): Ereignis als CloudEvents 1.0 bauen, gegen event.schema.json prüfen und
 * in derselben Transaktion wie die Änderung speichern, je aktivem Modul, das die Art abonniert hat, eine Zustellung.
 * Zugestellt wird erst nach dem Commit; ein Rollback verwirft Ereignis und Zustellung. Jedes Ereignis trägt den
 * W3C-Kontext `traceparent` der auslösenden Anfrage bzw. des Befehls (CloudEvents-Erweiterung, #51).
 */
final class Outbox
{
    /** Arten aus `spec/v2/event` (#36): geprüft gegen Version 2, wie sie der Empfang im Core prüft. */
    public const V2_TYPES = ['ident.access.changed'];

    /**
     * @param  array<string, mixed>  $data  nur IDs und Rollen (SP7), keine Namen oder E-Mail-Adressen
     * @param  ?string  $onlyModule  nur an dieses Modul (z. B. ident.role.changed an das betroffene Modul)
     * @return ?OutboxEvent null, wenn kein Modul die Art abonniert hat (dann wird nichts gespeichert)
     */
    public function record(string $type, array $data, ?string $subject = null, ?string $onlyModule = null): ?OutboxEvent
    {
        $event = CloudEvent::make((string) config('ident.events.source'), $type, $data, $subject);
        $event['traceparent'] = TraceContext::child();
        $payload = in_array($type, self::V2_TYPES, true)
            ? self::encodeV2($event)
            : CloudEvent::encode($event);   // prüft gegen das Schema, auch ohne Abnehmer

        $modules = ConnectedModule::query()->active()->whereNotNull('webhook_url')->orderBy('module_key')->get()
            ->filter(fn (ConnectedModule $m) => $m->consumes($type) && ($onlyModule === null || $m->module_key === $onlyModule));
        if ($modules->isEmpty()) {
            return null;
        }

        return DB::transaction(function () use ($event, $type, $subject, $payload, $modules) {
            $outbox = OutboxEvent::query()->create(['id' => $event['id'], 'type' => $type, 'subject' => $subject, 'payload' => $payload]);
            foreach ($modules as $module) {
                $delivery = EventDelivery::query()->create([
                    'event_id' => $outbox->id,
                    'module_id' => $module->id,
                    'status' => EventDelivery::PENDING,
                    'attempts' => 0,
                ]);
                // nach Ablauf der Frist holt «deliver-due» die Zustellung nach, falls der Auftrag verloren geht
                DeliverEvent::enqueue($delivery, afterCommit: true);
            }

            return $outbox;
        });
    }

    /** @param  array<string, mixed>  $event */
    private static function encodeV2(array $event): string
    {
        Schemas::assertValid('event', $event, 'v2');

        return (string) json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
