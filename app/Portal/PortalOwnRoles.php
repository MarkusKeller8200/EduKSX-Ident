<?php

namespace App\Portal;

use App\Access\OrganizationRoles;
use App\Models\OrganizationRole;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Eigene Rollen anlegen (#187): Den Schlüssel `org.<bereich>.<rolle>` bildet das Portal aus dem Namen. */
final class PortalOwnRoles
{
    public function __construct(private readonly PortalContext $context, private readonly OrganizationRoles $own, private readonly PortalRoles $roles) {}

    public function create(string $name, string $parent): OrganizationRole
    {
        if (! $this->context->can(AccessAdministration::ROLES_CREATE)) {
            throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
        }
        $name = trim($name);

        return DB::transaction(function () use ($name, $parent): OrganizationRole {
            $this->assertFree($name);
            $role = $this->own->create($this->context->organization(), $this->key($name, $parent), $parent, $name, $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL);
            $this->context->record('role.created', ['type' => 'role', 'id' => (string) $role->id], ['role' => $role->role_key, 'parent' => $parent]);

            return $role;
        });
    }

    /**
     * Rollen aus einer Liste prüfen und auf Wunsch anlegen. Die Grundrolle steht als Bezeichnung oder Schlüssel da.
     *
     * @param  list<array{name?: ?string, parent?: ?string}>  $rows
     * @return array{applied: bool, rows: list<array{line: int, name: string, parent: string, status: string, message: string}>}
     */
    public function import(array $rows, bool $apply): array
    {
        $organizationId = $this->context->organizationId();
        $known = [];
        foreach ($this->roles->options($organizationId) as $option) {
            $known[mb_strtolower($option['label'])] = $option['key'];
            $known[$option['key']] = $option['key'];
        }
        $names = array_map(fn (OrganizationRole $r): string => mb_strtolower($r->name), array_filter($this->roles->own($organizationId), fn (OrganizationRole $r): bool => $r->archived_at === null));
        $out = [];
        foreach ($rows as $i => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $parentText = trim((string) ($row['parent'] ?? ''));
            $parent = $known[mb_strtolower($parentText)] ?? null;
            [$status, $message] = match (true) {
                $name === '' => ['error', 'Der Name fehlt.'],
                mb_strlen($name) > 100 => ['error', 'Der Name ist zu lang (höchstens 100 Zeichen).'],
                in_array(mb_strtolower($name), $names, true) => ['same', 'Diese Rolle gibt es schon.'],
                $parent === null => ['error', 'Diese Grundrolle gibt es nicht.'],
                default => $this->try($name, $parent, $apply),
            };
            if ($status === 'ok') {
                $names[] = mb_strtolower($name);
            }
            $out[] = ['line' => $i + 1, 'name' => $name, 'parent' => $parent === null ? $parentText : $this->roles->label($parent, $organizationId), 'status' => $status, 'message' => $message];
        }

        return ['applied' => $apply, 'rows' => $out];
    }

    /** @return array{0: string, 1: string} */
    private function try(string $name, string $parent, bool $apply): array
    {
        try {
            DB::beginTransaction();
            $this->create($name, $parent);
            $apply ? DB::commit() : DB::rollBack();   // Vorschau: dieselben Regeln, aber nichts bleibt

            return ['ok', $apply ? 'Angelegt.' : 'Wird angelegt.'];
        } catch (ProblemException $e) {
            DB::rollBack();

            return ['error', PortalMessage::clean($e->getMessage())];
        }
    }

    /** Gleich heissende Rollen liessen sich in Listen und beim Import nicht unterscheiden. */
    public function assertFree(string $name, ?string $except = null): void
    {
        $key = mb_strtolower($name);
        foreach ($this->roles->options($this->context->organizationId()) as $option) {
            if ($option['key'] !== $except && mb_strtolower($option['label']) === $key) {
                throw new ProblemException(409, 'name_taken', "Eine Rolle «{$option['label']}» gibt es schon. Bitte einen anderen Namen wählen.");
            }
        }
    }

    private function key(string $name, string $parent): string
    {
        $area = RoleCatalog::isCustomKey($parent) ? explode('.', $parent)[1] : RoleCatalog::area($parent);
        if ($area === null) {
            throw new ProblemException(422, 'invalid_role', 'Von dieser Grundrolle lässt sich keine eigene Rolle ableiten.');
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($name, 'de'))), '_');
        $slug = substr(preg_match('/^[a-z]/', $slug) === 1 ? $slug : 'rolle_'.$slug, 0, 60);
        if ($slug === $area || str_starts_with($slug, $area.'_')) {
            $slug = 'rolle_'.$slug;   // der Schlüssel wiederholt den Bereich nicht
        }
        $slug = trim($slug, '_');
        $taken = OrganizationRole::query()->where('organization_id', $this->context->organizationId())->pluck('role_key')->all();
        for ($n = 1; ; $n++) {
            $key = "org.{$area}.{$slug}".($n === 1 ? '' : "_{$n}");
            if (! in_array($key, $taken, true)) {
                return $key;
            }
        }
    }
}
