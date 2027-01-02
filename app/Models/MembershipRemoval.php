<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Entzug aus einem Listenabgleich (#260, KONZEPT-IDENT SL4). Die Liste selbst steht nie hier; die Zugehörigkeiten nur bis zum Entscheid.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $state
 * @property list<string> $membership_ids
 * @property int $people
 * @property ?string $requested_by
 * @property ?string $decided_by
 * @property ?Carbon $decided_at
 * @property ?Carbon $created_at
 */
class MembershipRemoval extends Model
{
    use HasUuids, OptimisticLocking;

    public const REQUESTED = 'requested';

    public const DONE = 'done';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['membership_ids' => 'array', 'people' => 'integer', 'decided_at' => 'datetime'];
    }
}
