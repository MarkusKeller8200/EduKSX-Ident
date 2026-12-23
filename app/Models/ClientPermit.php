<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Vermerk des Betriebs zu einer Anwendung (OIDC-Client, #170). Personenbezug nur
 * über das Kürzel der Betreiberperson und, solange ein Antrag offen ist, das antragstellende Konto.
 *
 * @property string $id
 * @property string $client_id
 * @property string $kind
 * @property string $order_reference
 * @property string $operator
 * @property string $state
 * @property bool $school_consent Zustimmung der Schule zu `link_email` bei fester Organisation (FA8)
 * @property ?string $requested_by
 * @property ?string $requested_operator
 * @property ?Carbon $created_at
 */
class ClientPermit extends Model
{
    use HasUuids;

    /** «Nur Anmeldung»: Token ohne Rollen für Personen ohne Zuweisung (OA4 c). */
    public const LOGIN_ONLY = 'login_only';

    /** Bestätigte E-Mail-Adresse allein, für die Anzeige beim Verknüpfen (VK13). */
    public const LINK_EMAIL = 'link_email';

    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const KINDS = [self::LOGIN_ONLY, self::LINK_EMAIL];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['school_consent' => 'boolean'];
    }
}
