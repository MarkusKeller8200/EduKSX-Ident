<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zustellung eines Ereignisses an ein Modul (#9): offen, zugestellt oder fehlgeschlagen; Fehler nur als Status und
 * kurzer Code, nie mit Inhalten.
 *
 * @property string $id
 * @property string $event_id
 * @property string $module_id
 * @property string $status
 * @property int $attempts
 * @property ?Carbon $next_attempt_at
 * @property ?int $last_status
 * @property ?string $last_error
 * @property ?Carbon $delivered_at
 * @property-read OutboxEvent $event
 * @property-read ConnectedModule $module
 */
class EventDelivery extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'last_status' => 'integer', 'next_attempt_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    /** @return BelongsTo<OutboxEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(OutboxEvent::class, 'event_id');
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }
}
