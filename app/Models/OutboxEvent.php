<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ausgehendes S4-Ereignis (#9). `id` ist die Ereignis-ID (UUID v7), `payload` der signierte CloudEvents-Text.
 *
 * @property string $id
 * @property string $type
 * @property ?string $subject
 * @property string $payload
 */
class OutboxEvent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return HasMany<EventDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(EventDelivery::class, 'event_id');
    }
}
