<?php

namespace App\Outbox;

use App\Models\EventDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Auftrag in der Laravel-Warteschlange: eine Zustellung versuchen (#9). Wiederholungen plant der Zusteller selbst. */
final class DeliverEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param  int  $attempt  Zahl der Versuche beim Einreihen; ein Auftrag mit veraltetem Stand tut nichts */
    public function __construct(public readonly string $deliveryId, public readonly int $attempt = 0) {}

    public function handle(Deliverer $deliverer): void
    {
        $delivery = EventDelivery::query()->find($this->deliveryId);
        if ($delivery !== null) {
            $deliverer->deliver($delivery, $this->attempt);
        }
    }

    /** Einreihen: Frist bis zum Nachholen setzen, damit «deliver-due» denselben Versuch nicht nochmals einreiht. */
    public static function enqueue(EventDelivery $delivery, bool $afterCommit = false): void
    {
        $delivery->update(['next_attempt_at' => Deliverer::leaseUntil()]);
        $job = self::dispatch($delivery->id, (int) $delivery->attempts);
        if ($afterCommit) {
            $job->afterCommit();
        }
    }
}
