<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zugang zum Betreiberbereich, im Portal beantragt und von einer zweiten Betreiberperson genehmigt (#188). Nur `active` zählt.
 *
 * @property string $id
 * @property string $account_id
 * @property string $code
 * @property string $state
 * @property ?string $requested_by
 * @property string $requested_operator
 * @property ?string $approved_by
 * @property ?string $approved_operator
 * @property ?Carbon $decided_at
 * @property ?Carbon $ended_at
 * @property string $order_reference
 * @property-read Account $account
 */
class PortalOperator extends Model
{
    use HasUuids, OptimisticLocking;

    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const REJECTED = 'rejected';

    public const REVOKED = 'revoked';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
