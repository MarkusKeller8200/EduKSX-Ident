<?php

namespace App\Access;

use App\Models\AccessConfiguration;
use App\Models\ConnectedModule;
use App\Models\Organization;

/** Ein Modul an einer Schule mit dem Stand, der dort gilt: Manifest und freigegebene Version aus einem Lesevorgang (#183). */
final readonly class ModuleScope
{
    /**
     * @param  array<string, mixed>  $manifest  vom Betrieb freigegebene Fassung
     * @param  array<string, mixed>  $access  Fassung, wie sie an der Schule gilt
     */
    public function __construct(public ConnectedModule $module, public Organization $organization, public array $manifest,
        public array $access, public ?AccessConfiguration $published) {}

    /** @return list<string> */
    public function assignable(): array
    {
        return AssignableRoles::released($this->manifest, $this->published);
    }

    public function needsSecond(string $role): bool
    {
        return AssignableRoles::needsSecond($this->manifest, $this->published, $role);
    }

    /** Aussetzbar nur, wo die Schule die Vergabe im Modul freigegeben hat (VM16) und die Rolle es zulässt (VM11). */
    public function suspendable(string $role): bool
    {
        return $this->assignable() !== [] && AssignableRoles::suspendable($this->manifest, $this->published, $role);
    }
}
