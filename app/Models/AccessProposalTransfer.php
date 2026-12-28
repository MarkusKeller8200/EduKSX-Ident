<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Übergabe eines Moduls (#159, KONZEPT-IDENT IA12): ungeprüft, höchstens 10 Minuten bis zur Bestätigung.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $instance_id
 * @property string $nonce
 * @property list<array{sub: string, role: string, scopes: array<string, string>, valid_until?: string}> $entries
 * @property Carbon $expires_at
 * @property-read Organization $organization
 * @property-read ModuleInstance $instance
 */
class AccessProposalTransfer extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['entries', 'nonce'];

    protected function casts(): array
    {
        return ['entries' => 'array', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<ModuleInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ModuleInstance::class, 'instance_id');
    }
}
