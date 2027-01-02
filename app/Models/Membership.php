<?php

namespace App\Models;

use Carbon\CarbonInterface;
use EduKSX\Core\Data\RecordsDataChanges;
use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Zugehörigkeit eines Kontos zu einer Organisation (I14). Aus Edulog entsteht nur ein Vorschlag (`proposed`); erst ein
 * Organisations-Admin bestätigt (`confirmed`) und vergibt Modulrollen (I7). Jede Änderung landet in der Historie
 * (`data_changes`, #13); die Modulrollen schreibt App\Membership\Memberships als Eintrag `module_roles` dazu.
 *
 * @property string $account_id
 * @property string $organization_id
 * @property string $status
 * @property string $org_role
 * @property string $source
 * @property ?Carbon $decided_at
 * @property ?Carbon $confirmed_at erste Bestätigung (#118); bleibt bei erneuter Bestätigung
 * @property ?Carbon $admin_since
 * @property ?Carbon $valid_until Ende einer befristeten Zugehörigkeit, exklusiv (#260); leer = nicht befristet
 * @property ?Carbon $kept_at nach dem Ablauf geblieben, weil sonst niemand die Schule verwaltet (E48, #260)
 */
class Membership extends Model
{
    use HasUuids, OptimisticLocking, RecordsDataChanges;

    public const PROPOSED = 'proposed';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'confirmed_at' => 'datetime', 'admin_since' => 'datetime', 'valid_until' => 'datetime', 'kept_at' => 'datetime'];
    }

    /** Beginn der bestätigten Zugehörigkeit für Fristen (#118). */
    public function since(): ?CarbonInterface
    {
        return $this->confirmed_at ?? $this->decided_at ?? $this->created_at;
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

    /** @return HasMany<ModuleRole, $this> */
    public function moduleRoles(): HasMany
    {
        return $this->hasMany(ModuleRole::class);
    }
}
