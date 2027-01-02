<?php

namespace App\Portal;

use App\Access\RoleAssignments;
use App\Access\TransitionTransfers;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Membership;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Rollen im Portal vergeben und beenden (#151, VS8). Die Regeln stehen in {@see RoleAssignments}; hier kommt dazu, was
 * bisher der schriftliche Auftrag belegte: Hat die handelnde Person das Recht dazu, und ist es nicht ihr eigenes Konto?
 * Prüfung und Änderung laufen in einer Transaktion; Schritte tragen statt eines Auftrags eine eigene Referenz.
 */
final class PortalAssignments
{
    public function __construct(private readonly PortalContext $context, private readonly RoleAssignments $assignments,
        private readonly PortalRoles $roles, private readonly Memberships $memberships) {}

    /**
     * @param  bool  $secondPerson  immer als Antrag, auch wenn die Rolle sonst sofort gälte (vorgemerkte Rolle, EL2)
     * @param  array{role: string, scope?: ?string, scope_id?: ?string, from?: ?string, until?: ?string, basis?: ?string}  $input
     */
    public function grant(Account $account, array $input, bool $secondPerson = false): RoleAssignment
    {
        $this->assertMay(AccessAdministration::ASSIGNMENTS_CREATE);
        $this->assertOther((string) $account->id, 'Eine Rolle für das eigene Konto vergibt eine andere Person.');
        $organization = $this->context->organization();
        $role = $input['role'];
        if (! $this->roles->offered($role, (string) $organization->id)) {
            throw new ProblemException(422, 'role_not_offered', 'Diese Rolle lässt sich hier nicht vergeben.');
        }
        $type = ($input['scope'] ?? '') ?: 'organization';
        if (! in_array($type, PortalRoles::SCOPES, true)) {
            throw new ProblemException(422, 'invalid_scope', 'Dieser Geltungsbereich lässt sich hier nicht wählen.');
        }
        $scopes = $type === 'organization' ? ['organization' => (string) $organization->id] : [$type => trim((string) ($input['scope_id'] ?? ''))];
        $basis = trim((string) ($input['basis'] ?? ''));

        return DB::transaction(function () use ($organization, $account, $role, $scopes, $input, $basis, $secondPerson): RoleAssignment {
            // gegen doppelte Vergabe durch zwei Personen gleichzeitig
            Membership::query()->where('organization_id', $organization->id)->where('account_id', $account->id)->lockForUpdate()->get();
            $from = PortalDates::from($input['from'] ?? null);
            $until = PortalDates::until($input['until'] ?? null);
            if ($this->existing($account, $role, $scopes, $from, $until) !== null) {
                throw new ProblemException(409, 'already_assigned', 'Die Person hat diese Rolle schon, oder ein Antrag dafür ist offen. Eine Fortsetzung beginnt erst nach dem letzten Tag.');
            }
            $assignment = $this->assignments->request($organization, $account, $role, $scopes, $from, $until,
                $basis === '' ? null : $basis, $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL,
                $secondPerson || $this->assignments->needsSecondPerson($role, (string) $organization->id));
            $this->context->record($assignment->state === RoleAssignment::REQUESTED ? 'assignment.requested' : 'assignment.granted', $this->target($assignment),
                ['role' => $role, 'account_id' => $account->id, 'scopes' => array_keys($scopes)]);

            return $assignment;
        });
    }

    /**
     * Gleiche Rolle mit gleichem Geltungsbereich in einem Zeitraum, der sich überschneidet. Eine Fortsetzung nach dem Ende ist erlaubt.
     *
     * @param  array<string, string>  $scopes
     */
    public function existing(Account $account, string $role, array $scopes, DateTimeImmutable $from, ?DateTimeImmutable $until): ?RoleAssignment
    {
        if (isset($scopes['organization'])) {
            $scopes['organization'] = strtolower($scopes['organization']);
        }

        return RoleAssignment::query()->where('organization_id', $this->context->organizationId())->where('account_id', $account->id)->where('function_role', $role)
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))->get()
            ->first(fn (RoleAssignment $a): bool => $a->scopes == $scopes && ($a->valid_until === null || $a->valid_until > $from) && ($until === null || $a->valid_from < $until));
    }

    public function approve(RoleAssignment $assignment): void
    {
        $this->assertMay(AccessAdministration::APPROVALS_APPROVE);
        $this->step($assignment, 'assignment.approved', fn () => $this->assignments->approve($assignment, $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL));
    }

    /** Ablehnen kann, wer genehmigen darf; die antragstellende Person zieht damit den eigenen Antrag zurück. */
    public function reject(RoleAssignment $assignment): void
    {
        $own = $assignment->requested_by === $this->context->account()->id;
        if (! $own) {
            $this->assertMay(AccessAdministration::APPROVALS_APPROVE);
        }
        $this->step($assignment, $own ? 'assignment.withdrawn' : 'assignment.rejected',
            fn () => $this->assignments->reject($assignment, PortalContext::reference(), PortalOperators::SCHOOL));
    }

    public function suspend(RoleAssignment $assignment): void
    {
        $this->assertMay(AccessAdministration::ASSIGNMENTS_SUSPEND);
        $this->assertOther($assignment->account_id);
        $this->step($assignment, 'assignment.suspended', fn () => $this->assignments->suspend($assignment, PortalContext::reference(), PortalOperators::SCHOOL));
    }

    /** Wieder in Kraft setzen ist eine Vergabe: Die Informationssicherheit darf aussetzen, aber nicht selbst zurückgeben. */
    public function resume(RoleAssignment $assignment): void
    {
        $this->assertMay(AccessAdministration::ASSIGNMENTS_CREATE);
        $this->assertOther($assignment->account_id);
        $this->step($assignment, 'assignment.resumed', fn () => $this->assignments->resume($assignment, PortalContext::reference(), PortalOperators::SCHOOL));
    }

    public function revoke(RoleAssignment $assignment): void
    {
        $this->assertMay(AccessAdministration::ASSIGNMENTS_REVOKE);
        $this->assertOther($assignment->account_id);
        $this->step($assignment, 'assignment.revoked', fn () => $this->assignments->revoke($assignment, PortalContext::reference(), PortalOperators::SCHOOL));
    }

    public function review(RoleAssignment $assignment): void
    {
        $this->assertMay(AccessAdministration::REVIEWS_MANAGE);
        $this->assertOther($assignment->account_id, 'Die eigene Rolle bestätigt eine andere Person.');
        $this->step($assignment, 'assignment.reviewed', fn () => $this->assignments->review($assignment, $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL));
    }

    /** Zuweisung im Übertritt ohne Bindung erneuern (#244, UT17); verlangt wie jeder Schritt hier den frischen Passkey. */
    public function renew(RoleAssignment $assignment, bool $confirmed): void
    {
        $this->assertMay(AccessAdministration::ASSIGNMENTS_CREATE);
        $this->assertOther($assignment->account_id);
        if (! $confirmed) {
            throw new ProblemException(422, 'not_confirmed', 'Bitte zuerst bestätigen, dass die Person noch an der abgebenden Schule arbeitet.');
        }
        $this->step($assignment, 'assignment.renewed', fn () => app(TransitionTransfers::class)->renew($assignment, $this->context->account(), PortalContext::reference(), PortalOperators::SCHOOL),
            // was die Person ausdrücklich bestätigt hat, ohne Freitext (UT17)
            ['inquiry' => $assignment->function_role === TransitionTransfers::LEAD ? 'second_channel' : 'sending_school']);
    }

    /** @param  array<string, string>  $details */
    private function step(RoleAssignment $assignment, string $name, callable $change, array $details = []): void
    {
        DB::transaction(function () use ($assignment, $name, $change, $details): void {
            $change();
            if ($assignment->function_role === 'org_admin') {
                $this->memberships->syncOrgRole($assignment->account_id, $assignment->organization_id, $this->context->account());
            }
            $this->context->record($name, $this->target($assignment), ['role' => $assignment->function_role, 'account_id' => $assignment->account_id, ...$details]);
        });
    }

    /** @return array{type: string, id: string} */
    private function target(RoleAssignment $assignment): array
    {
        return ['type' => 'assignment', 'id' => (string) $assignment->id];
    }

    private function assertMay(string $right): void
    {
        if (! $this->context->can($right)) {
            throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
        }
    }

    private function assertOther(string $accountId, string $message = 'Rollen des eigenen Kontos ändert eine andere Person.'): void
    {
        if ($accountId === (string) $this->context->account()->id) {
            throw new ProblemException(403, 'portal_own_account', $message);
        }
    }
}
