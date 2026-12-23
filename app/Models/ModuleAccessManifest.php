<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Eine Fassung des Berechtigungsmanifests eines Moduls im Register der Rechte (E24, F7): Inhalt aus dem Steckbrief,
 * Fingerabdruck über den Inhalt, Freigabe durch den Plattformbetrieb. Eine neue Fassung wirkt erst nach der Freigabe
 * (E74, R29). Personenbezug nur in einem offenen Antrag auf neue Plattformrechte (#173): Konto und Kürzel, bis zum Entscheid.
 *
 * @property string $id
 * @property string $module_id
 * @property string $fingerprint
 * @property array<string, mixed> $access
 * @property ?Carbon $approved_at
 * @property ?string $approved_by
 * @property ?string $requested_by
 * @property ?string $requested_operator
 * @property ?Carbon $requested_at
 * @property ?string $requested_against Fingerabdruck der Fassung, die beim Antrag galt; leer = keine
 */
class ModuleAccessManifest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['access' => 'array', 'approved_at' => 'datetime', 'requested_at' => 'datetime'];
    }
}
