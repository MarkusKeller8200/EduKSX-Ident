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

    /**
     * Bezeichnungen der Rechte einer Rolle, wie sie an der Schule gelten.
     *
     * @return list<string>
     */
    public function labels(string $role): array
    {
        return array_map(fn (string $key): string => is_string($this->manifest['abilities'][$key]['label'] ?? null) ? $this->manifest['abilities'][$key]['label'] : $key,
            AssignableRoles::rights($this->manifest, $this->published, $role));
    }

    /** Prüfwert der Rechte einer Rolle: Bestätigt wird nur, was die Seite gezeigt hat. */
    public function seen(string $role): string
    {
        $rights = AssignableRoles::rights($this->manifest, $this->published, $role);
        sort($rights);

        return hash('sha256', implode('|', $rights));
    }

    /** Aussetzbar nur, wo die Schule die Vergabe im Modul freigegeben hat (VM16) und die Rolle es zulässt (VM11). */
    public function suspendable(string $role): bool
    {
        return $this->assignable() !== [] && AssignableRoles::suspendable($this->manifest, $this->published, $role);
    }
}
