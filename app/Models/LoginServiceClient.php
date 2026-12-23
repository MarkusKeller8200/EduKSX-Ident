<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Anwendung des Anmeldedienstes selbst, etwa Verwaltung, Anmeldeseite, Portal (#174, OA10). Personenbezug nur über das
 * Kürzel der Betreiberperson und, solange ein Antrag offen ist, das antragstellende Konto.
 *
 * @property string $id
 * @property string $client_id
 * @property string $label
 * @property string $purpose
 * @property string $state
 * @property ?string $requested_by
 * @property ?string $requested_operator
 * @property ?Carbon $requested_at
 * @property string $order_reference
 * @property string $operator
 * @property ?Carbon $created_at
 */
class LoginServiceClient extends Model
{
    use HasUuids;

    /** Aufnahme beantragt, wirkt noch nicht. */
    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    /** Entfernen beantragt; der Eintrag gilt bis zur Bestätigung weiter. */
    public const REMOVAL = 'removal';

    public const EFFECTIVE = [self::ACTIVE, self::REMOVAL];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime'];
    }
}
