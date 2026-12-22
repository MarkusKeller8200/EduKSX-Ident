<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Antrag für den ersten Organisations-Admin einer Schule (#36 T8, E54).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $account_id
 * @property string $confirming_function
 * @property ?string $guest_access_id
 * @property string $state
 * @property Carbon $expires_at
 * @property ?Carbon $decided_at
 * @property string $order_reference
 * @property string $operator
 * @property-read Account $account
 * @property-read Organization $organization
 */
class FirstAdminRequest extends Model
{
    use HasUuids, OptimisticLocking;

    public const OPEN = 'open';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    public const EXPIRED = 'expired';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'decided_at' => 'datetime'];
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
}
