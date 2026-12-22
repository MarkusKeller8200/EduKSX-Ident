<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Eigene Rolle einer Schule, `org.<bereich>.<rolle>` (#36 T6; R4, R20, R24, S10). Sie gilt für alle Module der
 * Organisation; Elternrolle und Schlüssel ändern sich nie, ein archivierter Schlüssel wird nicht neu vergeben.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $role_key
 * @property string $parent
 * @property string $name
 * @property ?string $requested_by
 * @property ?Carbon $archived_at
 * @property string $order_reference
 * @property string $operator
 */
class OrganizationRole extends Model
{
    use HasUuids, OptimisticLocking;

    protected $table = 'custom_roles';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }
}
