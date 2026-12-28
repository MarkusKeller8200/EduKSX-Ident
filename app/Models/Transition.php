<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Übertritt, wie ihn die Registry der aufnehmenden Organisation zuletzt gemeldet hat (#37, KONZEPT-IDENT §3d UT2). Die
 * Registry führt ihn; Ident hält nur Kennungen und Zustand. `single_cases` sind Pseudonyme einzelner Kinder (UT7) und
 * stehen nie in Protokollen, Meldungen oder Antworten.
 *
 * @property string $id
 * @property string $organization_id
 * @property int $school_year Schuljahr der Aufnahme (Jahr, in dem es beginnt)
 * @property string $state
 * @property int $sequence
 * @property list<string> $sending_organizations
 * @property list<string> $classes
 * @property list<string> $single_cases
 * @property ?Carbon $closed_at
 */
class Transition extends Model
{
    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** Nie in einer Ausgabe des ganzen Datensatzes (UT7). */
    protected $hidden = ['single_cases'];

    protected function casts(): array
    {
        return ['school_year' => 'integer', 'sequence' => 'integer', 'sending_organizations' => 'array', 'classes' => 'array',
            'single_cases' => 'array', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Spätestes Ende jeder Zuweisung (exklusiv, UT8): Ablauf des 31. Juli vor Beginn des Schuljahres der Aufnahme. */
    public function latestEnd(): CarbonImmutable
    {
        return self::latestEndOf($this->school_year);
    }

    public static function latestEndOf(int $schoolYear): CarbonImmutable
    {
        return CarbonImmutable::parse("{$schoolYear}-08-01 00:00:00", 'Europe/Zurich')->utc();
    }

    /**
     * Gemeldete Kennungen je Geltungsbereich.
     *
     * @return array<string, list<string>>
     */
    public function references(): array
    {
        return ['sending_organization' => $this->sending_organizations, 'transition_class' => $this->classes, 'transition_case' => $this->single_cases];
    }
}
