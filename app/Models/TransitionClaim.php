<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Einlösecode einer Person im Übertritt (#37, KONZEPT-IDENT UT14, UT16): Ident kennt nur Kennung und Hashwert. Eingelöst
 * bindet er das Konto, gibt aber kein Recht. Verbraucht, zurückgezogen oder verfallen bleibt nur die Kennung (`spent`).
 *
 * @property string $id
 * @property string $transition_id
 * @property string $claim_id
 * @property ?string $claim_hash
 * @property string $state
 * @property ?string $account_id
 * @property ?Carbon $expires_at
 * @property-read Transition $transition
 * @property-read ?Account $account
 */
class TransitionClaim extends Model
{
    use HasUuids;

    public const OPEN = 'open';

    public const REDEEMED = 'redeemed';

    public const SPENT = 'spent';

    protected $guarded = ['id'];

    protected $hidden = ['claim_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /** @return BelongsTo<Transition, $this> */
    public function transition(): BelongsTo
    {
        return $this->belongsTo(Transition::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** Hashwert, Frist und Konto löschen; die Kennung bleibt gegen ein erneutes Hinterlegen (IA13). */
    public function spend(): void
    {
        $this->forceFill(['state' => self::SPENT, 'claim_hash' => null, 'account_id' => null, 'expires_at' => null])->save();
    }
}
