<?php

namespace App\Console\Commands;

use App\Models\EventDelivery;
use App\Models\OutboxEvent;
use App\Outbox\DeliverEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Ausgangswarteschlange bedienen (#9):
 *
 *     php artisan ident:events list [--failed]
 *     php artisan ident:events retry <zustellung> | retry --failed
 *     php artisan ident:events deliver-due      (jede Minute geplant: fällige Wiederholungen)
 *     php artisan ident:events prune            (täglich: zugestellte nach 7, übrige nach höchstens 30 Tagen löschen)
 *     php artisan ident:events report           (täglich: endgültig gescheiterte Lösch- und Entzugsereignisse melden)
 *
 * Meldungen an den Betrieb (#88) tragen nur Art, Modulschlüssel, Anzahl und Zeitpunkt: kein `subject`, keine Konto-
 * oder Ereignis-ID.
 */
final class ManageEvents extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:events {action : list, retry, deliver-due, prune, report} {delivery? : ID der Zustellung (retry)}
        {--failed : nur fehlgeschlagene (list, retry)}
        {--operator= : Kürzel der Betreiberperson (retry; sonst IDENT_OPERATOR)}';

    protected $description = 'Ausgehende Ereignisse an Module anzeigen, erneut zustellen, fällige zustellen, alte löschen, gescheiterte melden';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'list' => $this->listDeliveries(),
            'retry' => $this->retry(),
            'deliver-due' => $this->deliverDue(),
            'prune' => $this->prune(),
            'report' => $this->report(),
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
        // aufgegebene Lösch- und Entzugsereignisse verschwinden hier endgültig: dem Betrieb melden (#88)
        foreach ($this->failedReportable($cutoff) as $row) {
            Log::critical('ident.events.dropped', $row);
        }
        $deleted += OutboxEvent::query()->where('created_at', '<', $cutoff)
            ->whereDoesntHave('deliveries', fn ($q) => $q->where('status', EventDelivery::PENDING))->delete();
        $this->line("{$deleted} Ereignis(se) gelöscht.");

        return self::SUCCESS;
    }

    /**
     * Endgültig gescheiterte Lösch- und Entzugsereignisse je Art und Modul dem Betrieb melden (#88, Plan S3 K7): eine
     * Zeile im Protokoll (Stufe «error», erscheint im Morgenbericht) und eine Tabelle für die Betreiberperson.
     */
    private function report(): int
    {
        $rows = $this->failedReportable();
        if ($rows->isEmpty()) {
            $this->line('Keine endgültig gescheiterten Lösch- oder Entzugsereignisse.');

            return self::SUCCESS;
        }
        foreach ($rows as $row) {
            Log::error('ident.events.undelivered', $row);
        }
        $this->table(['Art', 'Modul', 'Anzahl', 'Gescheitert seit'], $rows->map(fn (array $r) => array_values($r))->all());
        $this->warn('Ursache beheben, dann erneut zustellen: php artisan ident:events retry --failed (docs/BETRIEB.md §8).');

        return self::SUCCESS;
    }

    /**
     * Gescheiterte Zustellungen der gemeldeten Arten (`ident.events.report_types`), gruppiert nach Art und Modul.
     *
     * @return Collection<int, array{type: string, module: string, count: int, since: string}>
     */
    private function failedReportable(?Carbon $createdBefore = null): Collection
    {
        /** @var list<string> $types */
        $types = array_values(array_filter((array) config('ident.events.report_types', []), 'is_string'));

        return EventDelivery::query()->toBase()
            ->join('outbox_events', 'outbox_events.id', '=', 'event_deliveries.event_id')
            ->join('modules', 'modules.id', '=', 'event_deliveries.module_id')
            ->where('event_deliveries.status', EventDelivery::FAILED)
            ->whereIn('outbox_events.type', $types)
            // vor dem Löschen: nur Ereignisse, die «prune» jetzt löscht (alt genug, keine Zustellung mehr offen)
            ->when($createdBefore, fn ($q) => $q->where('outbox_events.created_at', '<', $createdBefore)
                ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('event_deliveries as open')
                    ->whereColumn('open.event_id', 'outbox_events.id')->where('open.status', EventDelivery::PENDING)))
            ->groupBy('outbox_events.type', 'modules.module_key')
            ->orderBy('modules.module_key')->orderBy('outbox_events.type')
            ->selectRaw('outbox_events.type as type, modules.module_key as module, count(*) as failed, min(event_deliveries.updated_at) as since')
            ->get()
            ->map(fn (object $r) => ['type' => (string) $r->type, 'module' => (string) $r->module, 'count' => (int) $r->failed,
                'since' => Carbon::parse((string) $r->since)->toIso8601String()])
            ->values();
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
