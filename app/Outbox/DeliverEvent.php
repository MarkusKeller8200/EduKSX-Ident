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

    public function __construct(public readonly string $deliveryId) {}

    public function handle(Deliverer $deliverer): void
    {
        $delivery = EventDelivery::query()->find($this->deliveryId);
        if ($delivery !== null) {
            $deliverer->deliver($delivery);
        }
    }
}
