<?php

namespace App\Access;

use App\Models\Organization;

/**
 * Angabe zur abgebenden Schule bei einer Zuweisung im Übertritt (#37, KONZEPT-IDENT §3d UT12). Die Kennung in der Meldung
 * der Registry ist zufällig, Ident kann die Schule daraus nicht ableiten: Wer die Zuweisung bestätigt, sagt es ausdrücklich.
 */
final readonly class SendingSchool
{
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
}
