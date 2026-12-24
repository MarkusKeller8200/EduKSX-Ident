<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Angeschlossenes Modul im Modulverzeichnis (#8). Signaturschlüssel verschlüsselt (APP_KEY); beim Wechsel gilt der
 * vorherige weiter, bis der Wechsel abgeschlossen ist. `manifest` ist der zuletzt geprüfte Steckbrief (S5).
 *
 * @property string $id
 * @property string $module_key
 * @property string $base_url
 * @property ?string $webhook_url
 * @property string $signing_key
 * @property ?string $signing_key_previous
 * @property bool $active
 * @property ?array<string, mixed> $manifest
 * @property ?Carbon $manifest_fetched_at
 * @property ?Carbon $signing_key_rotated_at
 * @property bool $key_pending im Portal erfasst, Schlüssel noch nicht ausgestellt (#188)
 * @property ?string $oidc_client_id
 * @property string $account_form Form des Bestandsabgleichs für neue Instanzen (#169)
 */
class ConnectedModule extends Model
{
    use HasUuids, OptimisticLocking;

    protected $table = 'modules';

    protected $guarded = ['id', 'lock_version'];

    protected $hidden = ['signing_key', 'signing_key_previous'];

    protected function casts(): array
    {
        return [
            'signing_key' => 'encrypted',
            'signing_key_previous' => 'encrypted',
            'active' => 'boolean',
            'key_pending' => 'boolean',
            'manifest' => 'array',
            'manifest_fetched_at' => 'datetime',
            'signing_key_rotated_at' => 'datetime',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('active', true);
    }

    public static function findByKey(string $key): ?self
    {
        return self::query()->where('module_key', $key)->first();
    }

    /** @return list<string> Rollen aus dem Steckbrief */
    public function roles(): array
    {
        return self::stringList($this->manifest['roles'] ?? []);
    }

    /** @return list<string> abonnierte Ereignisarten aus dem Steckbrief */
    public function eventsConsumed(): array
    {
        return self::stringList($this->manifest['events_consumed'] ?? []);
    }

    public function consumes(string $type): bool
    {
        return in_array($type, $this->eventsConsumed(), true);
    }

    /** @return list<string> gültige Signaturschlüssel, der aktuelle zuerst; der vorherige nur innerhalb der Frist (#76) */
    public function signingKeys(): array
    {
        $previous = $this->rotationExpired() ? null : $this->signing_key_previous;

        return array_values(array_filter([$this->signing_key, $previous], fn ($k) => is_string($k) && $k !== ''));
    }

    /** Läuft ein Schlüsselwechsel länger als `ident.modules.rotation_days`? */
    public function rotationExpired(): bool
    {
        return $this->signing_key_previous !== null && $this->signing_key_rotated_at !== null
            && $this->signing_key_rotated_at->lt(Carbon::now()->subDays((int) config('ident.modules.rotation_days', 7)));
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
