<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Vorschlag aus einem Modul (#159, KONZEPT-ROLLEN §8n): gibt nie ein Recht und steht in keinem Token. Nach dem Entscheid oder
 * dem Verfall bleibt nur ein Merker aus Konto, Rolle und Datum (UE7).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $module_id
 * @property string $account_id
 * @property string $role bisherige Rolle im Modul, ungeprüfte Angabe
 * @property string $state
 * @property ?string $valid_until letzter Tag, JJJJ-MM-TT
 * @property int $lapses
 * @property Carbon $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ConnectedModule $module
 * @property-read Organization $organization
 * @property-read Account $account
 */
class AccessProposal extends Model
{
    use HasUuids;

    public const OPEN = 'open';

    public const CONFIRMED = 'confirmed';

    /** Nie gespeichert, nur aus {@see outcome()}: Der Antrag wartet auf eine zweite Person. */
    public const REQUESTED = 'requested';

    public const REJECTED = 'rejected';

    public const LAPSED = 'lapsed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['lapses' => 'integer', 'expires_at' => 'datetime'];
    }

    /** Was daraus wurde: Ein Antrag, den die zweite Person noch prüft oder abgelehnt hat, ist nicht übernommen (UE6). */
    public function outcome(): string
    {
        return $this->state !== self::CONFIRMED ? $this->state : match ($this->assignment?->state) {
            RoleAssignment::REQUESTED => self::REQUESTED,
            RoleAssignment::REJECTED => self::REJECTED,
            default => self::CONFIRMED,
        };
    }

    /** @return BelongsTo<RoleAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(RoleAssignment::class, 'assignment_id');
    }

    /**
     * Offen und nicht verfallen.
     *
     * @return Builder<self>
     */
    public static function pending(): Builder
    {
        return self::query()->where('state', self::OPEN)->where('expires_at', '>', Carbon::now());
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
