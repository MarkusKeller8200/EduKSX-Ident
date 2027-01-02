<?php

namespace App\Http\Controllers\Portal;

use App\Models\Organization;
use App\Portal\PortalDates;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Zustimmung einer Schulgemeinde zur Liste, aus der andere Schulen die abgebende Gemeinde wählen (#244, KONZEPT-IDENT IA17):
 * ab Werk aus, erteilt und widerrufen von einer Admin-Person mit frischem Passkey, beides im Sicherheitsprotokoll.
 */
final class TransitionListController extends PortalController
{
    public function index(): Response
    {
        $organization = $this->organization();

        return Inertia::render('school/transition-list', ['organization' => ['id' => strtolower($organization->id), 'name' => $organization->name],
            'municipality' => $organization->kind === Organization::MUNICIPALITY, 'since' => PortalDates::show($organization->transition_listed_at)]);
    }

    public function update(Request $request): RedirectResponse
    {
        $listed = (bool) $request->validate(['listed' => ['required', 'boolean']])['listed'];

        return $this->attempt('transition-list', function () use ($listed): string {
            DB::transaction(function () use ($listed): void {
                $organization = Organization::query()->whereKey($this->context->organizationId())->lockForUpdate()->firstOrFail();
                if ($listed && $organization->kind !== Organization::MUNICIPALITY) {
                    throw new ProblemException(422, 'not_a_municipality', 'Ihre Organisation ist nicht als Schulgemeinde erfasst. Bitte beim Betrieb melden.');
                }
                if ($listed && preg_match(Organization::LISTABLE_NAME, $organization->name) !== 1) {
                    throw new ProblemException(422, 'name_not_listable', 'Der Name Ihrer Schulgemeinde enthält Zeichen, die in der Liste nicht erlaubt sind. Bitte beim Betrieb melden.');
                }
                if (($organization->transition_listed_at !== null) === $listed) {
                    return;
                }
                $organization->update(['transition_listed_at' => $listed ? now() : null]);
                $this->context->record($listed ? 'transition_list.granted' : 'transition_list.revoked');
            });

            return $listed ? 'Zustimmung erteilt. Ihre Schulgemeinde steht jetzt in der Liste.' : 'Zustimmung widerrufen. Ihre Schulgemeinde fehlt ab dem nächsten Abruf.';
        });
    }

    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->context->organizationId());
    }
}
