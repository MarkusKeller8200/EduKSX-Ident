<?php

namespace App\Http\Controllers\Portal;

use App\Portal\PortalImport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Rollen aus einer Liste importieren, zuerst als Vorschau (#186). */
final class ImportController extends PortalController
{
    public function show(): Response
    {
        return $this->page(null);
    }

    public function run(Request $request, PortalImport $import): Response
    {
        $data = $request->validate(['rows' => ['required', 'array', 'min:1', 'max:'.PortalImport::MAX_ROWS], 'rows.*.person' => ['nullable', 'string', 'max:320'], 'rows.*.role' => ['nullable', 'string', 'max:200'],
            'rows.*.from' => ['nullable', 'string', 'max:20'], 'rows.*.until' => ['nullable', 'string', 'max:20'], 'rows.*.basis' => ['nullable', 'string', 'max:100'], 'apply' => ['boolean']],
            ['rows.required' => 'Die Liste enthält keine Zeilen.', 'rows.max' => 'Höchstens '.PortalImport::MAX_ROWS.' Zeilen auf einmal. Bitte die Liste aufteilen.']);

        return $this->page($import->run(array_values($data['rows']), (bool) ($data['apply'] ?? false)));
    }

    /** @param  array<string, mixed>|null  $result */
    private function page(?array $result): Response
    {
        return Inertia::render('school/import', ['result' => $result, 'maxRows' => PortalImport::MAX_ROWS,
            'roles' => array_map(fn (array $o): array => ['key' => $o['key'], 'label' => $o['label'], 'second_person' => $o['second_person']], $this->roles->options($this->context->organizationId()))]);
    }
}
