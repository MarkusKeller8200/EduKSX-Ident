<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Feste Organisation einer Anwendung (OIDC-Client einer Instanz, #162). Nur `active` erlaubt Tokens; `ended` sperrt die
 * Anwendung. Nie ein Geheimnis.
 *
 * @property string $id
 * @property string $client_id
 * @property ?string $instance_id
 * @property ?string $module_id
 * @property ?string $organization_id null = Organisation gelöscht, die Anwendung ist gesperrt
 * @property string $bound_organization Kennung der Organisation, bleibt nach deren Löschung
 * @property string $state
 * @property ?string $requested_by
 * @property ?string $requested_operator
 * @property ?string $approved_by
 * @property ?Carbon $decided_at
 * @property ?Carbon $ended_at
 * @property ?string $order_reference
 * @property ?string $operator
 * @property ?Carbon $created_at
 * @property-read ?ConnectedModule $module
 * @property-read ?ModuleInstance $instance
 */
class ClientBinding extends Model
{
    use HasUuids, OptimisticLocking;

    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const ENDED = 'ended';

    public const REJECTED = 'rejected';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }

    /** @return BelongsTo<ModuleInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ModuleInstance::class, 'instance_id');
    }
}
