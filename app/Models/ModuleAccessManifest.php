<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Eine Fassung des Berechtigungsmanifests eines Moduls im Register der Rechte (E24, F7): Inhalt aus dem Steckbrief,
 * Fingerabdruck über den Inhalt, Freigabe durch den Plattformbetrieb. Eine neue Fassung wirkt erst nach der Freigabe
 * (E74, R29). Kein Personenbezug.
 *
 * @property string $id
 * @property string $module_id
 * @property string $fingerprint
 * @property array<string, mixed> $access
 * @property ?Carbon $approved_at
 * @property ?string $approved_by
 */
class ModuleAccessManifest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['access' => 'array', 'approved_at' => 'datetime'];
    }
}
