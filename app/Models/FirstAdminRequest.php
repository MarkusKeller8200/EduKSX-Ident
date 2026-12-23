<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Antrag für den ersten Organisations-Admin einer Schule (#36 T8, E54). Mit `assignment_id` bestätigt die Schule einen
 * offenen Antrag auf `org_admin`, den sonst niemand genehmigen kann (#188).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $account_id
 * @property string $confirming_function
 * @property ?string $guest_access_id
 * @property ?string $assignment_id
 * @property string $state
 * @property Carbon $expires_at
 * @property ?Carbon $decided_at
 * @property string $order_reference
 * @property string $operator
 * @property-read Account $account
 * @property-read Organization $organization
 * @property-read ?RoleAssignment $assignment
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

    /** @return BelongsTo<RoleAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(RoleAssignment::class);
    }

    /**
     * Noch zu entscheiden: offen, nicht abgelaufen, und der Antrag dahinter ist nicht schon anders erledigt.
     *
     * @return Builder<FirstAdminRequest>
     */
    public static function pending(): Builder
    {
        return self::query()->where('state', self::OPEN)->where('expires_at', '>', Carbon::now())
            ->where(fn ($q) => $q->whereNull('assignment_id')->orWhereHas('assignment', fn ($a) => $a->where('state', RoleAssignment::REQUESTED)));
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
