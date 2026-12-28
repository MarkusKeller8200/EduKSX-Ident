<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Von einem Modul angestossener Schritt, den die handelnde Person auf der Seite von Ident bestätigt (#183, VM7). Er gehört
 * genau einer Instanz, gilt 10 Minuten und einmal. Konten, die Ident nicht kennt, sind leer.
 *
 * @property string $id
 * @property string $instance_id
 * @property string $organization_id
 * @property ?string $actor_id
 * @property ?string $account_id
 * @property string $role
 * @property string $action
 * @property ?string $until letzter Tag, JJJJ-MM-TT
 * @property ?string $reason
 * @property string $return_path
 * @property ?string $outcome
 * @property ?string $state_hash
 * @property ?string $browser_hash
 * @property ?Carbon $login_started_at
 * @property ?Carbon $authenticated_at
 * @property Carbon $expires_at
 * @property-read ModuleInstance $instance
 * @property-read Organization $organization
 * @property-read ?Account $actor
 * @property-read ?Account $account
 */
class ModuleRoleStep extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['state_hash', 'browser_hash'];

    protected function casts(): array
    {
        return ['login_started_at' => 'datetime', 'authenticated_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function open(): bool
    {
        return $this->outcome === null && $this->expires_at > Carbon::now();
    }

    /** @return BelongsTo<ModuleInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ModuleInstance::class, 'instance_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'actor_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
