<?php

namespace App\Models;

use EduKSX\Core\Service\ServiceAccount;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Instanz eines Moduls mit eigenem Dienst-Token (#91, Bestandsabgleich BA5): genau ein Servicekonto aus eduksx/core,
 * gesperrt über dessen Status. Sieht nur die zugeordneten Organisationen (BA9). Kein Personenbezug.
 *
 * @property string $id
 * @property string $module_id
 * @property string $service_account_id
 * @property string $name
 * @property ?string $base_url eigene Adresse, sonst die des Moduls (#130)
 * @property ?string $oidc_client_id eigener Client, sonst der des Moduls (#130)
 * @property ?string $passkey_state zuletzt gelesener Stand: none, off, ready, on
 * @property bool $passkey_delivers
 * @property ?Carbon $passkey_read_at
 * @property ?Carbon $passkey_tried_at
 * @property ?Carbon $passkey_lowered_at
 * @property ?string $passkey_epoch
 * @property-read ConnectedModule $module
 * @property-read ServiceAccount $serviceAccount
 */
class ModuleInstance extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['passkey_delivers' => 'boolean', 'passkey_read_at' => 'datetime', 'passkey_tried_at' => 'datetime', 'passkey_lowered_at' => 'datetime'];
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }

    /** @return BelongsTo<ServiceAccount, $this> */
    public function serviceAccount(): BelongsTo
    {
        return $this->belongsTo(ServiceAccount::class, 'service_account_id');
    }

    /** @return BelongsToMany<Organization, $this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'module_instance_organizations', 'instance_id', 'organization_id');
    }

    /** @return list<string> IDs der zugeordneten Organisationen */
    public function organizationIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->organizations()->orderBy('organizations.id')->pluck('organizations.id')->map(fn ($id) => (string) $id)->values()->all();

        return $ids;
    }
}
