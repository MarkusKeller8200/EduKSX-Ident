<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Übergabe der Registry (#37, KONZEPT-IDENT UT14, IA13): ungeprüfte Auswahl, höchstens 10 Minuten bis zur Bestätigung.
 *
 * @property string $id
 * @property string $transition_id
 * @property string $instance_id
 * @property string $nonce
 * @property list<array{function_role: string, scope: array<string, string>, sending_organization: string, valid_until: string, sub?: string, claim_id?: string, anchor_organization_id?: string}> $entries
 * @property Carbon $expires_at
 * @property-read Transition $transition
 * @property-read ModuleInstance $instance
 */
class TransitionTransfer extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['entries', 'nonce'];

    protected function casts(): array
    {
        return ['entries' => 'array', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Transition, $this> */
    public function transition(): BelongsTo
    {
        return $this->belongsTo(Transition::class);
    }

    /** @return BelongsTo<ModuleInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ModuleInstance::class, 'instance_id');
    }
}
