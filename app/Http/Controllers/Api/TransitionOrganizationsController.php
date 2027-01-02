<?php

namespace App\Http\Controllers\Api;

use App\Instances\ModuleInstances;
use App\Models\ModuleInstance;
use App\Models\Organization;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Liste der wählbaren Schulgemeinden (#244; Architektur KONZEPT-IDENT IA17, UT17, `spec/v2/transition-organizations`):
 * `GET /api/v1/transition-organizations`, nur für Instanzen der Registry ({@see ModuleInstances::ORGANIZATIONS}).
 *
 * Nennt nur Kennung und Name der Schulgemeinden, die im Portal zugestimmt haben und deren Portal nicht gesperrt ist, ohne die
 * eigene Organisation. Gekürzt wird nie: Zu viele Einträge geben 503. Das Protokoll nennt nie, was die Schule auswählt.
 */
final class TransitionOrganizationsController
{
    use AnswersRegistry;

    public const ACTION = 'ident.transition_organizations';

    public const MAX = 1000;

    public function __invoke(Request $request): JsonResponse
    {
        $instance = $this->registry($request, 'ident-transition-organizations', $this->log(...));
        $own = $this->organizations($instance);
        if (count($own) !== 1) {
            // der Abruf gilt genau einer aufnehmenden Organisation; sie steht in der Antwort
            $this->log($instance, 'organization_unclear');

            throw ProblemException::common(403, 'forbidden', 'Diese Instanz ist nicht genau einer Organisation zugeordnet.');
        }
        $this->limit("ident-transition-organizations-day:{$instance->id}", (int) config('ident.transitions.organizations_per_day', 50), 86400, 1,
            fn () => $this->log($instance, 'too_many', $own[0]));

        $listed = Organization::query()->where('kind', Organization::MUNICIPALITY)->whereNotNull('transition_listed_at')->whereNotNull('portal_enabled_at')
            ->whereKeyNot($own[0])->orderBy('name')->orderBy('id')->limit(self::MAX + 1)->get(['id', 'name']);
        if ($listed->count() > self::MAX) {
            $this->log($instance, 'too_large', $own[0]);

            throw ProblemException::common(503, 'service_unavailable', 'Die Liste ist zu gross und wird nicht gekürzt ausgeliefert.');
        }
        $this->log($instance, 'ok', $own[0]);

        return new JsonResponse([
            'organization_id' => $own[0],
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'organizations' => $listed->map(fn (Organization $o): array => ['id' => strtolower($o->id), 'name' => $o->name])->values()->all(),
        ], 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function log(ModuleInstance $instance, string $outcome, ?string $organization = null): void
    {
        // zu viele Abrufe zusammengefasst: höchstens ein Eintrag je Instanz und Stunde (wie IA4)
        if ($outcome === 'too_many' && ! Cache::add("ident-transition-organizations-logged:{$instance->id}", true, 3600)) {
            return;
        }
        $own = $this->organizations($instance);
        SecurityLog::step(self::ACTION, ['type' => 'module_instance', 'id' => (string) $instance->id], $outcome === 'ok' ? 'ok' : 'denied',
            $organization ?? (count($own) === 1 ? $own[0] : null), ['outcome' => $outcome], null, new Actor('module', (string) $instance->id));
    }
}
