<?php

namespace App\Http\Controllers\Portal;

use App\Models\RoleAssignment;
use App\Portal\AuditReading;
use App\Portal\PortalAudit;
use App\Portal\PortalDates;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLogReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sicherheitsprotokoll der eigenen Schule (#189, VS11, VS12): auch die Schritte des Betriebs. Zuerst nennt die Person Zweck und
 * Geschäftsnummer (AI3, #243); ohne beides zeigt die Seite keine Einträge. Das Lesen steht selbst im Protokoll.
 */
final class AuditController extends PortalController
{
    public function purpose(Request $request): RedirectResponse
    {
        $category = $request->input('purpose');
        $case = is_string($request->input('case')) ? trim($request->input('case')) : '';
        if (! is_string($category) || AuditPurpose::problems($category, $case) !== []) {
            // Eingabe weder merken noch wiederholen: Dort könnte ein Name stehen
            return back(303)->withErrors(['purpose' => 'Bitte einen Zweck wählen und die Geschäftsnummer ohne Leerzeichen und ohne Namen angeben (mindestens eine Ziffer, höchstens 50 Zeichen).']);
        }
        (new AuditReading($request->session(), $this->context))->choose(new AuditPurpose($category, $case));

        return redirect()->route('portal.audit', [], 303);
    }

    public function index(Request $request): Response
    {
        $filter = $request->validate(['art' => ['nullable', 'in:'.implode(',', array_keys(PortalAudit::GROUPS))], 'von' => ['nullable', 'date_format:Y-m-d'], 'bis' => ['nullable', 'date_format:Y-m-d'],
            'seite' => ['nullable', 'integer', 'min:1', 'max:1000']]);
        $query = [];
        if (isset($filter['art'])) {
            $query['action'] = PortalAudit::GROUPS[$filter['art']][1];
        }
        if (isset($filter['von'])) {
            $query['from'] = Carbon::parse($filter['von'], PortalDates::ZONE)->startOfDay()->utc();
        }
        if (isset($filter['bis'])) {
            $query['to'] = Carbon::parse($filter['bis'], PortalDates::ZONE)->endOfDay()->utc();
        }
        $purpose = (new AuditReading($request->session(), $this->context))->current();
        $page = ['entries' => [], 'page' => 1, 'more' => false];
        if ($purpose !== null) {
            $page = SecurityLogReader::page($this->context->organizationId(), $purpose, $query, (int) ($filter['seite'] ?? 1));
            $this->context->record('audit.viewed', null, ['page' => $page['page'], 'filtered' => $query !== []] + $purpose->details());
        }
        $hidden = $this->singleCases($page['entries']);

        return Inertia::render('school/audit', [
            'entries' => array_map(fn (array $e): array => isset($hidden[$e['event_id']]) ? [...$this->entry($e), 'person' => null, 'role' => null] : $this->entry($e), $page['entries']),
            'page' => $page['page'],
            'more' => $page['more'],
            'filter' => ['art' => $filter['art'] ?? '', 'von' => $filter['von'] ?? '', 'bis' => $filter['bis'] ?? ''],
            'groups' => PortalAudit::filters(),
            'purpose' => $purpose === null ? null : ['label' => AuditReading::LABELS[$purpose->category], 'case' => $purpose->case],
            'purposes' => array_map(fn (string $value): array => ['value' => $value, 'label' => AuditReading::LABELS[$value]], AuditPurpose::CATEGORIES),
        ]);
    }

    /**
     * Schritte des Betriebs im Bereich dieser Schule mit Datum, Art und Auftrag (VS12), auch ohne das Recht auf das ganze
     * Protokoll. Der Leser des Core verlangt dafür Zweck und Geschäftsnummer (AI3); diese Seite liest aber niemandem nach, sie
     * legt der Schule offen, was der Betrieb bei ihr getan hat. Darum die eigene Abfrage: nur Organisation der Sitzung, nur der
     * Betrieb, nur diese Felder.
     */
    public function operator(Request $request): Response
    {
        $page = (int) ($request->validate(['seite' => ['nullable', 'integer', 'min:1', 'max:1000']])['seite'] ?? 1);
        $rows = DB::table((string) config('eduksx.security_log.table', 'security_events'))->where('organization_id', $this->context->organizationId())->where('actor_type', 'operator')
            ->orderByDesc('occurred_at')->orderByDesc('id')->offset(($page - 1) * SecurityLogReader::PER_PAGE)->limit(SecurityLogReader::PER_PAGE + 1)->get(['event_id', 'occurred_at', 'action', 'details']);

        return Inertia::render('school/operator-steps', [
            'entries' => $rows->take(SecurityLogReader::PER_PAGE)->map(function (object $row): array {
                $details = is_string($row->details) ? (array) json_decode($row->details, true) : [];

                return ['id' => $row->event_id, 'at' => self::time((string) $row->occurred_at), 'action' => PortalAudit::label((string) $row->action),
                    'person' => is_string($details['account_id'] ?? null) ? $this->actor($details['account_id']) : null, 'order' => is_string($details['order'] ?? null) ? $details['order'] : null];
            })->all(),
            'page' => $page,
            'more' => $rows->count() > SecurityLogReader::PER_PAGE,
        ]);
    }

    private static function time(string $at): string
    {
        return Carbon::parse($at, 'UTC')->setTimezone(PortalDates::ZONE)->format('d.m.Y H:i');
    }

    /**
     * Einträge zu einer Rolle für ein einzelnes Kind: Person und Rolle sieht nur, wer Rollen vergibt, und die Person selbst
     * (KONZEPT-IDENT UT7). Der Eintrag bleibt stehen, weil jede Vergabe im Protokoll steht (IA13).
     *
     * @param  list<array{event_id: string, target_type: string|null, target_id: string|null, details: array<array-key, mixed>}>  $entries
     * @return array<string, true>
     */
    private function singleCases(array $entries): array
    {
        if ($this->context->can(AccessAdministration::ASSIGNMENTS_CREATE)) {
            return [];
        }
        $of = [];
        foreach ($entries as $e) {
            $id = $e['target_type'] === 'assignment' ? $e['target_id'] : ($e['details']['assignment_id'] ?? null);
            if (is_string($id) && Str::isUuid($id)) {
                $of[$e['event_id']] = strtolower($id);
            }
        }
        $cases = RoleAssignment::query()->whereKey(array_values(array_unique($of)))->whereNotNull('scopes->transition_case')->where('account_id', '!=', $this->context->account()->id)->pluck('id')->flip();

        return array_map(fn (): bool => true, array_filter($of, fn (string $id): bool => $cases->has($id)));
    }

    /**
     * @param  array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}  $e
     * @return array{id: string, at: string, action: string, by: string, person: ?string, role: ?string, result: string}
     */
    private function entry(array $e): array
    {
        $account = $e['details']['account_id'] ?? ($e['target_type'] === 'account' ? $e['target_id'] : null);
        $role = $e['details']['role'] ?? null;

        return ['id' => $e['event_id'], 'at' => self::time($e['occurred_at']), 'action' => PortalAudit::label($e['action']),
            'by' => match ($e['actor_type']) {
                'operator' => 'Betrieb',
                'system' => 'System',
                'guest' => 'Externe Person',
                default => $e['actor_id'] === null ? 'Unbekannt' : $this->actor($e['actor_id']),
            },
            'person' => is_string($account) ? $this->actor($account) : null,
            'role' => is_string($role) ? $this->roles->label($role, $this->context->organizationId()) : null,
            'result' => $e['result'] ?? (is_string($e['details']['result'] ?? null) ? $e['details']['result'] : 'ok')];
    }
}
