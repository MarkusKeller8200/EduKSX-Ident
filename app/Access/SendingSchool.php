<?php

namespace App\Access;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Angabe zur abgebenden Schule bei einer Zuweisung im Übertritt (#37, KONZEPT-IDENT §3d UT12). Die Kennung in der Meldung
 * der Registry ist zufällig, Ident kann die Schule daraus nicht ableiten: Wer die Zuweisung bestätigt, sagt es ausdrücklich.
 */
final readonly class SendingSchool
{
    /** Ohne Bindung gilt eine Zuweisung höchstens so viele Tage ab der Bestätigung (UT17). */
    public const UNBOUND_DAYS = 90;

    private function __construct(public ?Organization $organization) {}

    /** Ident führt die Schule: Die Zuweisung endet mit der Zugehörigkeit der Person dort. */
    public static function in(Organization $organization): self
    {
        return new self($organization);
    }

    /** Ident führt die Schule nicht: Die Zuweisung stützt sich allein auf die Bestätigung je Person (UT6). */
    public static function notInIdent(): self
    {
        return new self(null);
    }

    /** Ende einer heute bestätigten Zuweisung ohne Bindung (UT17, exklusiv): Mitternacht in der Schweiz, nie mehr als 90 Tage. */
    public static function unboundEnd(): CarbonImmutable
    {
        return Carbon::now()->toImmutable()->setTimezone(AssignmentReview::ZONE)->startOfDay()->addDays(self::UNBOUND_DAYS)->utc();
    }
}
