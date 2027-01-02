<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Organisation (Schule, Schulgemeinde, Gemeinde). `id` ist die Plattform-ID (DB-Standard E3).
 *
 * @property string $id
 * @property string $name
 * @property ?string $canton
 * @property ?Carbon $portal_enabled_at Portal eingeschaltet (#150, VS16)
 * @property ?string $privacy_notice_url
 * @property ?string $privacy_notice_version
 * @property ?string $kind Art, gesetzt vom Betrieb; leer = nicht angegeben (#244, UT17)
 * @property ?Carbon $transition_listed_at Zustimmung zur Liste der Schulgemeinden für die Registry (#244, IA17)
 */
class Organization extends Model
{
    use HasUuids, OptimisticLocking;

    public const MUNICIPALITY = 'municipality';

    /** Name, wie ihn `spec/v2/transition-organizations` erlaubt: ohne Steuerzeichen, @, < und >, höchstens 200 Zeichen. */
    public const LISTABLE_NAME = '/^[^\x{0000}-\x{001f}\x{007f}@<>]{1,200}$/Du';

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['portal_enabled_at' => 'datetime', 'transition_listed_at' => 'datetime'];
    }

    /** @return HasMany<OrganizationAlias, $this> */
    public function aliases(): HasMany
    {
        return $this->hasMany(OrganizationAlias::class);
    }

    public function addAlias(string $alias): OrganizationAlias
    {
        return $this->aliases()->firstOrCreate(['alias_normalized' => self::normalize($alias)], ['alias' => $alias]);
    }

    public static function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }

    /** Organisation zu einer Edulog-Institution (`o`): über den Namen oder ein Kürzel. */
    public static function findByInstitution(string $institution): ?self
    {
        $key = self::normalize($institution);
        if ($key === '') {
            return null;
        }

        return self::query()->whereRaw('lower(name) = ?', [$key])->first()
            ?? self::query()->whereHas('aliases', fn ($q) => $q->where('alias_normalized', $key))->first();
    }
}
