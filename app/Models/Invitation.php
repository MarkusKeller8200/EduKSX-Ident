<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Einladung einer Person in eine Organisation (#152, KONZEPT-IDENT EL1–EL13): immer als `member`, einmal gültig. Die
 * Adresse liegt verschlüsselt, dazu ein Hash mit Schlüssel für die Eindeutigkeit; vom Link gibt es nur den Hash (EL8).
 * Mit dem Ende der Einladung sind alle drei leer (EL9).
 *
 * @property string $id
 * @property string $organization_id
 * @property ?string $email
 * @property ?string $email_hash
 * @property ?string $token_hash
 * @property string $state
 * @property ?string $invited_by
 * @property bool $by_operator
 * @property ?string $accepted_by
 * @property string $notice_version
 * @property ?string $address_match
 * @property ?string $noted_role vorgemerkte Funktionsrolle (#257, EL2); leer, sobald sie vergeben ist oder die Einladung ohne Annahme endet
 * @property Carbon $expires_at
 * @property ?Carbon $decided_at
 * @property-read Organization $organization
 */
class Invitation extends Model
{
    use HasUuids, OptimisticLocking;

    public const OPEN = 'open';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const EXPIRED = 'expired';

    /** Adresse der Anmeldung gegenüber der eingeladenen: bestätigt gleich, gleich ohne Bestätigung, anders. */
    public const SAME_ADDRESS = 'same';

    public const UNVERIFIED_ADDRESS = 'unverified';

    public const OTHER_ADDRESS = 'other';

    protected $guarded = ['id', 'lock_version'];

    protected $hidden = ['email', 'email_hash', 'token_hash'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'by_operator' => 'boolean', 'expires_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
