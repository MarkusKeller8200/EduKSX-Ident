<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Modulzuweisung (#183, KONZEPT-ROLLEN §8m VM2): genau eine Rolle eines Moduls für eine Person in einer Organisation, im
 * Modul vergeben, immer befristet und für die ganze Organisation. Nur `active` gibt Rechte; `requested` wartet auf die
 * zweite Person (VM5), `resting` ruht, weil die Rolle seit der Vergabe weitreichende Rechte erhalten hat (VM3).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $module_id
 * @property string $account_id
 * @property string $role
 * @property string $state
 * @property string $token_id
 * @property bool $second_person
 * @property ?Carbon $valid_from
 * @property Carbon $valid_until
 * @property ?string $granted_by
 * @property ?string $approved_by
 * @property ?Carbon $decided_at
 * @property ?Carbon $ended_at
 * @property ?string $end_reason
 * @property-read Account $account
 * @property-read Organization $organization
 * @property-read ConnectedModule $module
 */
class ModuleAssignment extends Model
{
    use HasUuids, OptimisticLocking;

    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const RESTING = 'resting';

    public const ENDED = 'ended';

    public const REJECTED = 'rejected';

    /** Laufend: höchstens eine je Person, Rolle, Modul und Organisation. */
    public const RUNNING = [self::ACTIVE, self::RESTING];

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['second_person' => 'boolean', 'valid_from' => 'datetime', 'valid_until' => 'datetime', 'decided_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }
}
