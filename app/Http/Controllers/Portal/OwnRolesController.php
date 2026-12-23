<?php

namespace App\Http\Controllers\Portal;

use App\Access\OrganizationRoles;
use App\Models\OrganizationRole;
use App\Portal\PortalContext;
use App\Portal\PortalOperators;
use App\Portal\PortalOwnRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Eigene Rollen der Schule anlegen, umbenennen, archivieren und aus einer Liste übernehmen (#187). */
final class OwnRolesController extends PortalController
{
    public function store(Request $request, PortalOwnRoles $own): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'parent' => ['required', 'string', 'max:120']],
            ['name.required' => 'Bitte einen Namen angeben.', 'parent.required' => 'Bitte eine Grundrolle wählen.']);

        return $this->attempt('role.create', function () use ($own, $data): string {
            $own->create($data['name'], $data['parent']);

            return "Eigene Rolle «{$data['name']}» angelegt. Sie gibt zuerst dieselben Rechte wie ihre Grundrolle.";
        });
    }

    public function rename(Request $request, string $role, OrganizationRoles $roles, PortalOwnRoles $own): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']], ['name.required' => 'Bitte einen Namen angeben.']);
        $current = $this->find($role);

        return $this->attempt('role.rename', function () use ($current, $roles, $own, $data): string {
            DB::transaction(function () use ($current, $roles, $own, $data): void {
                $own->assertFree(trim($data['name']), $current->role_key);
                $roles->rename($current, trim($data['name']), PortalContext::reference(), PortalOperators::SCHOOL);
                $this->context->record('role.renamed', ['type' => 'role', 'id' => (string) $current->id], ['role' => $current->role_key]);
            });

            return 'Rolle umbenannt.';
        });
    }

    public function archive(string $role, OrganizationRoles $roles): RedirectResponse
    {
        $current = $this->find($role);

        return $this->attempt('role.archive', function () use ($current, $roles): string {
            DB::transaction(function () use ($current, $roles): void {
                $roles->archive($current, PortalContext::reference(), PortalOperators::SCHOOL);
                $this->context->record('role.archived', ['type' => 'role', 'id' => (string) $current->id], ['role' => $current->role_key]);
            });

            return 'Rolle archiviert. Sie lässt sich nicht mehr vergeben.';
        });
    }

    public function importForm(): Response
    {
        return Inertia::render('school/import-roles', ['result' => null, 'parents' => $this->parents()]);
    }

    /** Vorschau (`apply` leer) oder Übernahme der Zeilen; die Datei selbst liest der Browser. */
    public function import(Request $request, PortalOwnRoles $own): Response
    {
        $data = $request->validate(['rows' => ['required', 'array', 'min:1', 'max:200'], 'rows.*.name' => ['nullable', 'string', 'max:5000'], 'rows.*.parent' => ['nullable', 'string', 'max:5000'], 'apply' => ['boolean']]);

        return Inertia::render('school/import-roles', ['result' => $own->import(array_values($data['rows']), (bool) ($data['apply'] ?? false)), 'parents' => $this->parents()]);
    }

    /** @return list<array{value: string, label: string}> */
    private function parents(): array
    {
        return array_values(array_map(fn (array $o): array => ['value' => $o['key'], 'label' => $o['label']],
            array_filter($this->roles->options($this->context->organizationId()), fn (array $o): bool => $o['key'] !== 'org_admin')));
    }

    private function find(string $key): OrganizationRole
    {
        return OrganizationRole::query()->where('organization_id', $this->context->organizationId())->where('role_key', $key)->firstOrFail();
    }
}
