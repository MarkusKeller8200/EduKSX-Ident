<?php

namespace App\Http\Controllers\Portal;

use App\Access\ModuleRoleRefused;
use App\Models\Account;
use App\Models\FirstAdminRequest;
use App\Models\Membership;
use App\Models\RoleAssignment;
use App\Modules\ModuleRejected;
use App\Portal\PortalContext;
use App\Portal\PortalDates;
use App\Portal\PortalMessage;
use App\Portal\PortalOperators;
use App\Portal\PortalRoles;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;

/** Gemeinsames der Seiten im Portal (#150): Schritte ausführen, Abweisungen protokollieren, Angaben für die Anzeige. */
abstract class PortalController
{
    public function __construct(protected readonly PortalContext $context, protected readonly PortalRoles $roles) {}

    /**
     * Schritt ausführen. Eine Regel, die ihn abweist, steht im Protokoll (VS11) und als Meldung auf der Seite.
     *
     * @param  callable(): (string|null)  $step  gibt die Erfolgsmeldung zurück
     */
    protected function attempt(string $name, callable $step, ?string $to = null): RedirectResponse
    {
        try {
            $message = $step();
        } catch (ProblemException|ModuleRejected|ModuleRoleRefused $e) {
            $this->context->record('refused', null, ['step' => $name, 'cause' => match (true) {
                $e instanceof ProblemException => $e->problemCode,
                $e instanceof ModuleRoleRefused => $e->cause,
                default => 'module_rejected',
            }], 'denied');

            return back(303)->with('error', PortalMessage::clean($e->getMessage()));
        } catch (StaleModel|QueryException|DeadlockException $e) {
            // zwei Personen am selben Datensatz: doppelter Eintrag, Verklemmung oder gescheiterte Reihenfolge; alles andere ist ein Fehler
            if ($e instanceof QueryException && ! $e instanceof UniqueConstraintViolationException && ! in_array((string) $e->getCode(), ['40P01', '40001'], true)) {
                throw $e;
            }

            return back(303)->with('error', 'Der Stand hat sich inzwischen geändert. Bitte prüfen und den Schritt wiederholen.');
        }

        return ($to === null ? back(303) : redirect($to, 303))->with('success', $message);
    }

    /**
     * Datensatz der eigenen Organisation; alles andere gibt es für diese Sitzung nicht (VS6).
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    protected function own(string $model, string $id): Model
    {
        /** @var T */
        return $model::query()->where('organization_id', $this->context->organizationId())->findOrFail($id);
    }

    public static function name(?Account $account): string
    {
        $name = trim((string) $account?->display_name);

        return $name === '' ? 'Ohne Namen' : $name;
    }

    /** Art des Anmeldewegs (VS10), nie eine Kennung des Anbieters. */
    protected static function login(?Account $account): string
    {
        return $account?->edulog_tech_id !== null ? 'Edulog' : 'Konto bei Ident';
    }

    /**
     * @return array{id: string, role: string, label: string, state: string, scope: string, from: ?string, until: ?string, requested_by: string, approved_by: ?string,
     *     own_request: bool, future: bool, expired: bool, reviewed: ?string, by_operator: bool, basis: ?string}
     */
    protected function assignment(RoleAssignment $a): array
    {
        $organization = (string) $a->organization_id;
        $body = $a->approved_by === null && $a->function_role === 'org_admin' && $a->state !== RoleAssignment::REQUESTED
            && FirstAdminRequest::query()->where('assignment_id', $a->id)->where('state', FirstAdminRequest::CONFIRMED)->exists();
        $school = $a->operator === PortalOperators::SCHOOL;

        return ['id' => $a->id, 'role' => $a->function_role, 'label' => $this->roles->label($a->function_role, $organization), 'state' => $a->state,
            'scope' => self::scope($a->scopes), 'from' => PortalDates::show($a->valid_from), 'until' => PortalDates::lastDay($a->valid_until),
            'requested_by' => $this->actor($a->requested_by, $school), 'approved_by' => $body ? 'der vorgesetzten Stelle' : ($a->approved_by === null ? null : $this->actor($a->approved_by, $school)),
            'own_request' => $a->requested_by === $this->context->account()->id, 'future' => $a->valid_from > now(),
            'expired' => $a->valid_until !== null && $a->valid_until <= now(), 'reviewed' => PortalDates::show($a->reviewed_at), 'by_operator' => ! $school, 'basis' => $a->basis];
    }

    /**
     * Geltungsbereich in Worten; die Kennung eines einzelnen Kindes nie (UT7).
     *
     * @param  array<string, string>  $scopes
     */
    private static function scope(array $scopes): string
    {
        $labels = PortalRoles::scopeLabels();

        return implode(', ', array_map(fn (string $type, string $id): string => $type === 'organization' ? $labels[$type] : (in_array($type, ScopeTypes::HIDDEN, true) ? ScopeTypes::label($type) : ($labels[$type] ?? (ScopeTypes::has($type) ? ScopeTypes::label($type) : $type)).' '.$id), array_keys($scopes), $scopes));
    }

    /** @var array<string, string> */
    private array $names = [];

    /** Handelnde Person nur mit Namen, wenn sie zur eigenen Schule gehört (VS6). */
    protected function actor(?string $accountId, bool $school = true): string
    {
        if ($accountId === null) {
            return $school ? 'Konto gelöscht' : 'Betrieb';
        }

        return $this->names[$accountId] ??= self::name(Membership::query()->where('organization_id', $this->context->organizationId())
            ->where('account_id', $accountId)->with('account')->first()?->account);
    }
}
