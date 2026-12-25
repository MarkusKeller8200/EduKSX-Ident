<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Aussetzung einer Modulrolle einer Person (#183, KONZEPT-ROLLEN §8m VM10): Das Token führt die Rolle bis zum Ende nicht
 * mehr, gleich ob sie aus einer Funktion oder einer Modulzuweisung stammt. Grund nur aus der Liste {@see REASONS}; er
 * verlässt Ident nie über eine Schnittstelle.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $module_id
 * @property string $account_id
 * @property string $role
 * @property string $reason
 * @property string $state
 * @property ?Carbon $since
 * @property Carbon $until
 * @property ?string $suspended_by
 * @property ?string $approved_by
 * @property ?Carbon $ended_at
 * @property ?string $end_reason
 * @property-read Account $account
 * @property-read Organization $organization
 * @property-read ConnectedModule $module
 */
class RoleSuspension extends Model
{
    use HasUuids, OptimisticLocking;

    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const ENDED = 'ended';

    public const REJECTED = 'rejected';

    /** Abschliessende Liste (VM10): weder Gesundheit noch Verdacht, Disziplin oder Leistung. */
    public const REASONS = [
        'task_paused' => 'Aufgabe ruht vorübergehend',
        'long_absence' => 'längere Abwesenheit',
        'responsibility_unclear' => 'Zuständigkeit wird geklärt',
        'requested_by_person' => 'auf Wunsch der Person',
    ];

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['since' => 'datetime', 'until' => 'datetime', 'ended_at' => 'datetime'];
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
