<?php

namespace App\Models;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Eine Version der Berechtigungskonfiguration einer Organisation für ein Modul (#36 T6; R30, R39, R40): die Abweichungen
 * von der Vorlage und der freigegebene Stand des Manifests. Nur die veröffentlichte gilt.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $module_id
 * @property int $version
 * @property int $base_version
 * @property string $state
 * @property array<string, list<string>> $content
 * @property array<string, array<string, string>> $released
 * @property ?array{role: string, for: list<string>, task: string, order: string} $access_release Freigabe der Zugangsrolle (#161, GR3); null = keine
 * @property ?array{roles: list<string>, granters: list<string>, task: string, order: string} $assignable_release Freigabe der Vergabe im Modul (#183, VM19); null = keine
 * @property bool $accepts_update
 * @property bool $needs_approval
 * @property ?string $binding
 * @property ?string $requested_by
 * @property ?string $approved_by
 * @property ?Carbon $approved_at
 * @property ?Carbon $published_at
 * @property ?Carbon $ended_at
 * @property string $order_reference
 * @property string $operator
 * @property-read ConnectedModule $module
 * @property-read Organization $organization
 */
class AccessConfiguration extends Model
{
    use HasUuids, OptimisticLocking;

    public const DRAFT = 'draft';

    public const VALIDATED = 'validated';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const SUPERSEDED = 'superseded';

    public const OPEN = [self::DRAFT, self::VALIDATED, self::SUBMITTED, self::APPROVED];

    protected $guarded = ['id', 'lock_version'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'base_version' => 'integer', 'content' => 'array', 'released' => 'array', 'access_release' => 'array', 'assignable_release' => 'array',
            'accepts_update' => 'boolean', 'needs_approval' => 'boolean', 'approved_at' => 'datetime',
            'published_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<ConnectedModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(ConnectedModule::class, 'module_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
