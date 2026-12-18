<?php

namespace App\Console\Commands;

use App\Models\EventDelivery;
use App\Models\OutboxEvent;
use App\Outbox\DeliverEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Ausgangswarteschlange bedienen (#9):
 *
 *     php artisan ident:events list [--failed]
 *     php artisan ident:events retry <zustellung> | retry --failed
 *     php artisan ident:events deliver-due      (jede Minute geplant: fällige Wiederholungen)
 *     php artisan ident:events prune            (täglich: zugestellte nach 7, übrige nach höchstens 30 Tagen löschen)
 */
final class ManageEvents extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:events {action : list, retry, deliver-due, prune} {delivery? : ID der Zustellung (retry)}
        {--failed : nur fehlgeschlagene (list, retry)}
        {--operator= : Kürzel der Betreiberperson (retry; sonst IDENT_OPERATOR)}';

    protected $description = 'Ausgehende Ereignisse an Module anzeigen, erneut zustellen, fällige zustellen, alte löschen';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'list' => $this->listDeliveries(),
            'retry' => $this->retry(),
            'deliver-due' => $this->deliverDue(),
            'prune' => $this->prune(),
            default => $this->reject('Unbekannte Aktion «'.$this->argument('action').'».'),
        };
    }

    private function listDeliveries(): int
    {
        $query = EventDelivery::query()->with(['event', 'module'])->latest()->limit(50);
        if ($this->option('failed')) {
            $query->where('status', EventDelivery::FAILED);
        }
        $this->table(['Zustellung', 'Ereignis', 'Art', 'Modul', 'Status', 'Versuche', 'Letzter Fehler', 'Nächster Versuch'],
            $query->get()->map(fn (EventDelivery $d) => [$d->id, $d->event_id, $d->event->type, $d->module->module_key, $d->status,
                $d->attempts, $d->last_error ?? '–', $d->next_attempt_at?->toIso8601String() ?? '–'])->all());

        return self::SUCCESS;
    }

    private function retry(): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $id = $this->argument('delivery');
        if (! $this->option('failed') && ! is_string($id)) {
            return $this->reject('ID der Zustellung oder --failed angeben.');
        }
        $query = EventDelivery::query()->where('status', '!=', EventDelivery::DELIVERED);
        $deliveries = $this->option('failed') ? $query->where('status', EventDelivery::FAILED)->get() : $query->whereKey($id)->get();
        if ($deliveries->isEmpty()) {
            return $this->reject('Keine offene oder fehlgeschlagene Zustellung gefunden.');
        }
        foreach ($deliveries as $delivery) {
            $delivery->update(['status' => EventDelivery::PENDING, 'attempts' => 0]);
            DeliverEvent::enqueue($delivery);
        }
        $this->audit('events.retried', null, ['deliveries' => $deliveries->pluck('id')->all()]);
        $this->info($deliveries->count().' Zustellung(en) neu angestossen.');

        return self::SUCCESS;
    }

    private function deliverDue(): int
    {
        $due = EventDelivery::query()->where('status', EventDelivery::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', Carbon::now()))
            ->orderBy('next_attempt_at')->limit(500)->get();
        foreach ($due as $delivery) {
            DeliverEvent::enqueue($delivery);
        }
        $this->line($due->count().' fällige Zustellung(en) angestossen.');

        return self::SUCCESS;
    }

    private function prune(): int
    {
        // zugestellte Ereignisse kurz, übrige höchstens 30 Tage; offene bleiben, bis sie zugestellt oder aufgegeben sind
        $delivered = Carbon::now()->subDays(max(1, (int) config('ident.events.delivered_retention_days', 7)));
        $cutoff = Carbon::now()->subDays(min(30, max(1, (int) config('ident.events.retention_days', 30))));
        $deleted = OutboxEvent::query()->where('created_at', '<', $delivered)
            ->whereDoesntHave('deliveries', fn ($q) => $q->where('status', '!=', EventDelivery::DELIVERED))->delete();
        $deleted += OutboxEvent::query()->where('created_at', '<', $cutoff)
            ->whereDoesntHave('deliveries', fn ($q) => $q->where('status', EventDelivery::PENDING))->delete();
        $this->line("{$deleted} Ereignis(se) gelöscht.");

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
