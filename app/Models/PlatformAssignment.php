<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Plattformrolle eines Kontos in genau einem Modul (#36 T8; R45, E41, E87, E88): keine Organisation, keine
 * Geltungsbereiche, immer befristet. Zustände wie {@see RoleAssignment}; nur `active` gibt Rechte.
 *
 * @property string $id
 * @property string $module_id
 * @property string $account_id
 * @property string $role
 * @property string $tier
 * @property string $state
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable $valid_until
 * @property ?string $requested_by
 * @property string $requested_operator
 * @property ?string $approved_by
 * @property ?Carbon $decided_at
 * @property ?Carbon $resumed_at
 * @property ?string $sighted_by
 * @property ?Carbon $sighted_at
 * @property ?string $reviewed_by
 * @property ?Carbon $reviewed_at
 * @property ?Carbon $ended_at
 * @property string $order_reference
 * @property string $operator
 * @property-read Account $account
 * @property-read ConnectedModule $module
 */
class PlatformAssignment extends Model
{
    use HasUuids, OptimisticLocking;

    /** Stufe der Vergabe mit zweiter Person (E41). */
    public const STANDARD = 'standard';

    /** Fachliche Plattformrolle ohne zweite Person (E87, E88). */
    public const LIGHT = 'light';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'decided_at' => 'datetime',
            'resumed_at' => 'datetime',
            'sighted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }
}
