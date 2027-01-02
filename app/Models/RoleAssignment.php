<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zuweisung einer Funktionsrolle an ein Konto in genau einer Organisation (#36, Rollenkonzept «Zuweisung und Zugang»):
 * kombinierte Geltungsbereiche (je Typ eine ID, R17), Beginn und Ende in UTC (Ende exklusiv), Grundlage nur als
 * Referenz (E49, Auflage A3). Nur `active` gibt Rechte; `requested` wartet auf die zweite Person (E36, E43, E67).
 * Wer beantragt und genehmigt hat, steht als Konto; welche Betreiberperson den Befehl ausgeführt hat und auf welchen
 * schriftlichen Auftrag der Schule, als Kürzel und Referenz (Auflage A6, HI12).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $account_id
 * @property ?string $sending_organization_id abgebende Schule im Übertritt, wenn Ident sie führt (#37, UT12)
 * @property ?string $transition_sending_id Kennung der abgebenden Schulgemeinde aus einer Übergabe der Registry (#37, UT14); nie im Token
 * @property ?string $transition_claim_id Kennung des Einlösecodes aus der Übergabe (#37, UT14)
 * @property string $function_role
 * @property array<string, string> $scopes
 * @property CarbonImmutable $valid_from
 * @property ?CarbonImmutable $valid_until
 * @property ?string $basis
 * @property string $state
 * @property ?string $requested_by
 * @property ?string $approved_by
 * @property ?Carbon $decided_at
 * @property ?Carbon $resumed_at
 * @property ?Carbon $ended_at
 * @property ?Carbon $reviewed_at
 * @property ?string $reviewed_by
 * @property ?Carbon $review_reported_at
 * @property ?Carbon $unbound_confirmed_at im Übertritt ohne Bindung: letzte Bestätigung, ab der die 90 Tage laufen (UT17)
 * @property string $order_reference
 * @property string $operator
 * @property-read Account $account
 * @property-read Organization $organization
 * @property-read ?Organization $sendingOrganization
 */
class RoleAssignment extends Model
{
    use HasUuids, OptimisticLocking;

    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const REVOKED = 'revoked';

    public const REJECTED = 'rejected';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'decided_at' => 'datetime',
            'resumed_at' => 'datetime',
            'unbound_confirmed_at' => 'datetime',
            'ended_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'review_reported_at' => 'datetime',
        ];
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

    /** @return BelongsTo<Organization, $this> */
    public function sendingOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Wertobjekt des Core für dessen reine Regeln und die Auflösung (R44); `$as` prüft wie eine andere Rolle (Grundrolle). */
    public function toCore(?string $as = null): Assignment
    {
        return new Assignment(Assignment::PERSON, (string) $this->account_id, strtolower((string) $this->organization_id),
            $as ?? $this->function_role, [], $this->scopes, $this->valid_from->toDateTimeImmutable(),
            $this->valid_until?->toDateTimeImmutable(), $this->basis);
    }
}
