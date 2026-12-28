<?php

namespace App\Portal;

use App\Access\AccessProposals;
use App\Access\ModuleRoles;
use App\Models\AccessProposal;
use App\Models\Account;
use App\Models\Membership;
use App\Models\RoleAssignment;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Vorschläge aus Modulen im Schulportal entscheiden (#159, KONZEPT-ROLLEN §8n UE5, UE6). Was höchstens entstehen darf, sagt
 * {@see AccessProposals::choices()}; vergeben wird über denselben Weg wie jede andere Rolle, mit allen Regeln.
 */
final class PortalProposals
{
    /** So lange sieht die Person einen Entscheid in ihrem Bereich. */
    private const SHOWN_DAYS = 30;

    public function __construct(private readonly PortalContext $context, private readonly AccessProposals $proposals, private readonly PortalAssignments $assignments,
        private readonly ModuleRoles $moduleRoles) {}

    /**
     * Übernehmen.
     *
     * @param  ?string  $role  Funktionsrolle; null = nur die Rolle in diesem Modul
     * @param  ?string  $basis  Vertrag, Auftrag oder Verfahren, wo die Rolle es verlangt (E49)
     * @return bool true = gilt sofort, false = wartet auf eine zweite Person
     */
    public function confirm(AccessProposal $proposal, ?string $role, ?string $until, ?string $basis = null): bool
    {
        $until = $until === '' ? null : $until;

        return DB::transaction(function () use ($proposal, $role, $until, $basis): bool {
            // Zugehörigkeit zuerst, wie beim Austritt: sonst warten beide aufeinander
            Membership::query()->where('organization_id', $proposal->organization_id)->where('account_id', $proposal->account_id)->lockForUpdate()->get(['id']);
            $current = $this->current($proposal);
            $this->assertOther($current);
            if ($current->valid_until !== null && ($until === null || $until > $current->valid_until)) {
                throw new ProblemException(422, 'proposal_until', 'Der letzte Tag darf nicht nach dem bisherigen Ende liegen.');
            }
            $choices = $this->proposals->choices($current, (string) $this->context->account()->id);
            if ($role === null ? ! $choices['alone'] : ! in_array($role, array_column($choices['roles'], 'key'), true)) {
                throw new ProblemException(409, 'proposal_changed', 'So lässt sich der Vorschlag nicht übernehmen. Der Stand hat sich geändert.');
            }
            $assignment = null;
            if ($role === null) {
                $this->moduleRoles->takeOver($current->module, $current->organization, $this->context->account(), $current->account, $current->role, $until, PortalContext::reference());
            } else {
                $needed = array_find($choices['roles'], fn (array $r): bool => $r['key'] === $role)['basis'] ?? true;
                if ($needed && trim((string) $basis) === '') {
                    throw new ProblemException(422, 'proposal_basis', 'Diese Rolle braucht eine Grundlage: Vertrag, Auftrag oder Verfahren.');
                }
                $assignment = $this->assignments->grant($current->account, ['role' => $role, 'until' => $until, 'basis' => $needed ? $basis : "vorschlag/{$current->id}"]);
            }
            $this->proposals->close($current, AccessProposal::CONFIRMED, $assignment?->id);
            $this->context->record('proposal.confirmed', ['type' => 'proposal', 'id' => $current->id], ['module' => $current->module->module_key, 'account_id' => $current->account_id, 'role' => $role ?? $current->role]);

            return $assignment === null || $assignment->state === RoleAssignment::ACTIVE;
        }, 3);
    }

    public function reject(AccessProposal $proposal): void
    {
        DB::transaction(function () use ($proposal): void {
            $current = $this->current($proposal);
            $this->assertOther($current);
            $this->proposals->close($current, AccessProposal::REJECTED);
            $this->context->record('proposal.rejected', ['type' => 'proposal', 'id' => $current->id], ['module' => $current->module->module_key, 'account_id' => $current->account_id]);
        }, 3);
    }

    /**
     * Eigener Bereich (UE9): offene Vorschläge und die Entscheide der letzten Tage, je Schule.
     *
     * @return array<string, list<array{id: string, module: string, role: string, state: string, until: ?string}>>
     */
    public static function own(Account $account): array
    {
        $out = [];
        $rows = AccessProposal::query()->where('account_id', $account->id)->with(['module', 'assignment'])->where('expires_at', '>', Carbon::now())
            ->where(fn ($q) => $q->where('state', AccessProposal::OPEN)->orWhere(fn ($d) => $d->whereIn('state', [AccessProposal::CONFIRMED, AccessProposal::REJECTED])->where('updated_at', '>', Carbon::now()->subDays(self::SHOWN_DAYS))))
            ->orderBy('role')->get();
        foreach ($rows as $row) {
            $out[$row->organization_id][] = ['id' => $row->id, 'module' => PortalRoles::moduleName($row->module), 'role' => $row->role, 'state' => $row->outcome(),
                'until' => $row->state === AccessProposal::OPEN ? PortalDates::lastDay($row->expires_at) : null];
        }

        return $out;
    }

    private function current(AccessProposal $proposal): AccessProposal
    {
        return AccessProposal::pending()->whereKey($proposal->id)->lockForUpdate()->with(['module', 'organization', 'account'])->first()
            ?? throw new ProblemException(409, 'proposal_closed', 'Dieser Vorschlag ist nicht mehr offen.');
    }

    private function assertOther(AccessProposal $proposal): void
    {
        if ($proposal->account_id === $this->context->account()->id) {
            throw new ProblemException(403, 'portal_own_account', 'Über den Vorschlag zum eigenen Konto entscheidet eine andere Person.');
        }
    }
}
