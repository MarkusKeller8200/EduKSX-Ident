<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Vermerk des Betriebs zu einer Anwendung (OIDC-Client, #170). Kein Personenbezug ausser dem Kürzel der Betreiberperson.
 *
 * @property string $id
 * @property string $client_id
 * @property string $kind
 * @property string $order_reference
 * @property string $operator
 * @property ?Carbon $created_at
 */
class ClientPermit extends Model
{
    use HasUuids;

    /** «Nur Anmeldung»: Token ohne Rollen für Personen ohne Zuweisung (OA4 c). */
    public const LOGIN_ONLY = 'login_only';

    /** Bestätigte E-Mail-Adresse allein, für die Anzeige beim Verknüpfen (VK13). */
    public const LINK_EMAIL = 'link_email';

    public const KINDS = [self::LOGIN_ONLY, self::LINK_EMAIL];

    protected $guarded = ['id'];
}
