<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Passkey-Pflicht einer Organisation oder der Plattformrollen (#118, PP10). `enabled_at` ist das erste Einschalten und
 * bleibt beim Aus- und Wiedereinschalten: Eine abgelaufene Frist beginnt so nie von vorn.
 *
 * @property string $id
 * @property string $scope
 * @property ?string $organization_id
 * @property bool $active
 * @property Carbon $enabled_at
 * @property int $grace_days
 */
class PasskeyPolicy extends Model
{
    use HasUuids, OptimisticLocking;

    public const PLATFORM = 'platform';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'enabled_at' => 'datetime', 'grace_days' => 'integer'];
    }
}
