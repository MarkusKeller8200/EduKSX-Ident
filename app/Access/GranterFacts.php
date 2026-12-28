<?php

namespace App\Access;

/** Was für die Schritte einer handelnden Person in einem Modul an einer Schule gleich bleibt (#183): einmal gelesen, für viele Personen verwendet. */
final readonly class GranterFacts
{
    /**
     * @param  bool  $reviewPending  Schritte aus dem Modul sind länger als 30 Tage ungesichtet (VM13)
     * @param  bool  $openMatters  die Person hat einen offenen Antrag oder einen ungesichteten Schritt (VM11 d)
     * @param  int  $suspendedToday  Aussetzungen der Person am heutigen Tag (VM10)
     */
    public function __construct(public bool $reviewPending, public bool $openMatters, public int $suspendedToday) {}
}
