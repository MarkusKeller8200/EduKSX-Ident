<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rechte eines Dienstes (Dienstkonto in Zitadel) in genau einem Zielmodul, für eine Organisation oder die Plattform
 * (#132). Zustände wie {@see RoleAssignment}; nur `active` gibt Rechte. Nie ein Geheimnis.
 *
 * @property string $id
 * @property string $name
 * @property string $issuer
 * @property string $subject
 * @property string $module_id
 * @property ?string $organization_id null = Plattform
 * @property list<string> $scopes
 * @property string $state
 * @property CarbonImmutable $valid_until
 * @property ?string $requested_by
 * @property string $requested_operator
 * @property ?string $approved_by
 * @property ?string $release_reference Freigabe der ADV des Moduls (E36)
 * @property ?Carbon $decided_at
 * @property ?Carbon $ended_at
 * @property ?string $last_issued_on
 * @property string $order_reference
 * @property string $operator
 * @property ?string $purpose Zweck (DT8), ohne Namen von Personen
 * @property ?string $responsible_id verantwortliche Person (DT8)
 * @property ?Carbon $responsible_lost_at seit wann sie keinen wirksamen Zugang mehr hat (MX15)
 * @property ?Carbon $created_at
 * @property-read ConnectedModule $module
 */
class ServiceGrant extends Model
{
    use HasUuids, OptimisticLocking;

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'valid_until' => 'immutable_datetime', 'decided_at' => 'datetime', 'ended_at' => 'datetime',
            'responsible_lost_at' => 'datetime'];
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }
}
