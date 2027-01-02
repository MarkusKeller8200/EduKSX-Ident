<?php

namespace App\Portal;

use App\Access\RoleAssignments;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\ProviderLogin;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Einladungen (#152, KONZEPT-IDENT EL1–EL13, SL1–SL3). Die Admin-Person erhält den Link genau einmal und gibt
 * ihn selbst weiter, oder Ident verschickt ihn ({@see PortalMail}, EL12, #192). Der Schlüssel steht im Link hinter «#» und erreicht so weder
 * Zugriffsprotokolle noch fremde Seiten.
 */
final class PortalInvitations
{
    /** Beendete Zeilen bleiben so lange sichtbar (EL9). */
    public const KEEP_DAYS = 30;

    private const SESSION = 'portal_invitation';

    private const IDENTITY = 'portal_invitation_identity';

    public function __construct(private readonly PortalContext $context, private readonly Memberships $memberships, private readonly RoleAssignments $assignments,
        private readonly PortalRoles $roles, private readonly PortalRights $rights) {}

    /**
     * Einladungen aussprechen; der Klartext des Links steht nur in dieser Antwort.
     *
     * @param  list<string>  $addresses
     * @param  ?string  $role  vorgemerkte Funktionsrolle, nur bei einer einzelnen Adresse (#257, EL2, SL1)
     * @return array{created: list<array{id: string, email: string, link: string}>, skipped: list<array{email: string, reason: string}>}
     */
    public function invite(array $addresses, ?string $role = null): array
    {
        if (! $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE)) {
            throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
        }
        $organization = $this->context->organization();
        $addresses = array_values(array_unique(array_filter(array_map(fn (string $a): string => mb_strtolower(trim($a)), $addresses), fn (string $a): bool => $a !== '')));
        if ($role !== null && count($addresses) !== 1) {
            throw new ProblemException(422, 'role_for_list', 'Eine Rolle lässt sich nur bei einer einzelnen Einladung vormerken, nicht für eine Liste.');
        }
        if ($role !== null && ! $this->roles->isNotable($role, (string) $organization->id)) {
            throw new ProblemException(422, 'role_not_notable', 'Diese Rolle lässt sich nicht vormerken. Bitte nach der Annahme unter «Personen» vergeben oder beantragen.');
        }
        $version = (string) $organization->privacy_notice_version;
        if ($version === '') {
            throw new ProblemException(409, 'notice_missing', 'Für Ihre Schule ist noch kein Datenschutzhinweis hinterlegt. Ohne ihn sind keine Einladungen möglich.');
        }

        return DB::transaction(function () use ($addresses, $organization, $role): array {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // Obergrenze auch bei zwei Admins gleichzeitig
            foreach (Invitation::query()->where('organization_id', $organization->id)->where('state', Invitation::OPEN)->where('expires_at', '<=', Carbon::now())->lockForUpdate()->get() as $old) {
                self::expire($old);   // sonst sperrt eine abgelaufene ihre Adresse bis zum stündlichen Lauf
            }
            $free = (int) config('ident.portal.invitations_per_day', 50)
                - Invitation::query()->where('organization_id', $organization->id)->where('created_at', '>', Carbon::now()->subDay())->count();
            $members = Membership::query()->where('organization_id', $organization->id)->where('status', Membership::CONFIRMED)->with('account')->get()
                ->map(fn (Membership $m): string => mb_strtolower((string) $m->account?->email))->filter()->flip();
            $created = [];
            $skipped = [];
            foreach ($addresses as $email) {
                $reason = match (true) {
                    strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false => 'Keine gültige E-Mail-Adresse.',
                    isset($members[$email]) => 'Gehört schon zu Ihrer Schule.',
                    Invitation::query()->where('organization_id', $organization->id)->where('email_hash', self::hash($organization, $email))->exists() => 'Eine Einladung ist schon offen.',
                    count($created) >= $free => 'Die Obergrenze von '.(int) config('ident.portal.invitations_per_day', 50).' Einladungen in 24 Stunden ist erreicht.',
                    default => null,
                };
                if ($reason !== null) {
                    $skipped[] = ['email' => mb_substr($email, 0, 254), 'reason' => $reason];

                    continue;
                }
                [$invitation, $link] = self::issue($organization, $email, ['invited_by' => $this->context->account()->id, 'noted_role' => $role]);
                $this->context->record('invitation.created', ['type' => 'invitation', 'id' => (string) $invitation->id], ['staff_declared' => true] + ($role === null ? [] : ['role' => $role]));
                $created[] = ['id' => (string) $invitation->id, 'email' => $email, 'link' => $link];
            }

            return ['created' => $created, 'skipped' => $skipped];
        });
    }

    /**
     * Erste Person einer Schule ohne Admin-Person (#188): Ohne Edulog gibt es sonst niemanden, der jemanden einladen könnte. Der
     * Betrieb handelt im Auftrag der Schule. Eine neue Einladung ersetzt die bisherige; die Admin-Rolle entsteht daraus nicht (E54).
     */
    public function inviteFirst(Organization $organization, #[\SensitiveParameter] string $email, string $order): string
    {
        $email = mb_strtolower(trim($email));

        return DB::transaction(function () use ($organization, $email, $order): string {
            $current = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            if ($current->portal_enabled_at === null || (string) $current->privacy_notice_version === '') {
                throw new ProblemException(409, 'portal_closed', 'Bitte zuerst das Portal für diese Schule freischalten.');
            }
            if ($this->assignments->hasOrgAdmin($current)) {
                throw new ProblemException(409, 'has_admin', 'Diese Schule hat eine Admin-Person. Weitere Personen lädt sie selbst ein.');
            }
            if (Membership::query()->where('organization_id', $current->id)->where('status', '!=', Membership::REJECTED)->with('account')->get()->contains(fn (Membership $m): bool => mb_strtolower((string) $m->account?->email) === $email)) {
                throw new ProblemException(409, 'already_member', 'Diese Adresse gehört schon zu einer Person dieser Schule. Eine Einladung braucht es nicht.');
            }
            foreach (Invitation::query()->where('organization_id', $current->id)->where('state', Invitation::OPEN)
                ->where(fn (Builder $q) => $q->where('by_operator', true)->orWhere('email_hash', self::hash($current, $email)))->lockForUpdate()->get() as $old) {
                self::end($old, Invitation::WITHDRAWN);
            }
            [$invitation, $link] = self::issue($current, $email, ['by_operator' => true]);
            $this->context->recordOperator('first_admin.invited', (string) $current->id, ['invitation_id' => $invitation->id, 'order' => $order]);

            return $link;
        });
    }

    public function withdrawFirst(Organization $organization): void
    {
        DB::transaction(function () use ($organization): void {
            $current = self::first($organization) ?? throw new ProblemException(409, 'invitation_closed', 'Diese Einladung ist nicht mehr offen.');
            self::end($this->open((string) $current->id), Invitation::WITHDRAWN);
            $this->context->recordOperator('first_admin.uninvited', (string) $organization->id, ['invitation_id' => $current->id]);
        });
    }

    /** Offene Einladung des Betriebs an die erste Person */
    public static function first(Organization $organization): ?Invitation
    {
        return Invitation::query()->where('organization_id', $organization->id)->where('by_operator', true)->where('state', Invitation::OPEN)->where('expires_at', '>', Carbon::now())->first();
    }

    /**
     * @param  array{invited_by?: string, by_operator?: bool, noted_role?: ?string}  $by
     * @return array{0: Invitation, 1: string} Einladung und Link; der Klartext steht nur hier
     */
    private static function issue(Organization $organization, string $email, array $by): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $invitation = Invitation::query()->create(['organization_id' => $organization->id, 'email' => $email, 'email_hash' => self::hash($organization, $email),
            'token_hash' => hash('sha256', $token), 'state' => Invitation::OPEN, 'notice_version' => (string) $organization->privacy_notice_version,
            'expires_at' => Carbon::now()->addDays((int) config('ident.portal.invitation_days', 14)), ...$by]);

        return [$invitation, route('portal.invitation').'#'.$token];
    }

    public function withdraw(Invitation $invitation): void
    {
        if (! $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE)) {
            throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
        }
        DB::transaction(function () use ($invitation): void {
            self::end($this->open((string) $invitation->id), Invitation::WITHDRAWN);
            $this->context->record('invitation.withdrawn', ['type' => 'invitation', 'id' => (string) $invitation->id]);
        });
    }

    /** Portal der Schule gesperrt: Alle offenen Einladungen enden, die Adressen sind gelöscht (VS16). */
    public static function endAll(Organization $organization): int
    {
        $open = Invitation::query()->where('organization_id', $organization->id)->where('state', Invitation::OPEN)->lockForUpdate()->get();
        foreach ($open as $invitation) {
            self::end($invitation, Invitation::WITHDRAWN);
        }

        return $open->count();
    }

    /** @param  Builder<Organization>  $query */
    private static function released(Builder $query): void
    {
        $query->whereNotNull('portal_enabled_at');
    }

    /** Link einlösen: merkt die Einladung in der Sitzung. Falsch, benutzt und verfallen sehen gleich aus. */
    public function enter(Session $session, #[\SensitiveParameter] string $token): bool
    {
        $invitation = strlen($token) > 100 ? null : Invitation::query()->where('token_hash', hash('sha256', $token))->where('state', Invitation::OPEN)->where('expires_at', '>', Carbon::now())
            ->whereHas('organization', self::released(...))->first();
        if ($invitation === null) {
            SecurityLog::step('ident.portal.invitation.refused', null, 'denied', null, []);

            return false;
        }
        $session->put(self::SESSION, ['id' => (string) $invitation->id, 'hash' => $invitation->token_hash]);
        $session->forget(self::IDENTITY);

        return true;
    }

    /** Offene Einladung dieser Sitzung; der Hash bindet sie an den eingelösten Link. */
    public static function pending(Session $session): ?Invitation
    {
        $data = $session->get(self::SESSION);
        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['hash'] ?? null)) {
            return null;
        }

        return Invitation::query()->whereKey($data['id'])->where('token_hash', $data['hash'])->where('state', Invitation::OPEN)->where('expires_at', '>', Carbon::now())
            ->whereHas('organization', self::released(...))->with('organization')->first();
    }

    public static function remember(Session $session, #[\SensitiveParameter] ProviderLogin $login): void
    {
        $session->regenerate();
        $text = fn (string $key, int $max): ?string => is_string($login->claims[$key] ?? null) && trim($login->claims[$key]) !== '' ? mb_substr(trim($login->claims[$key]), 0, $max) : null;
        $session->put(self::IDENTITY, ['issuer' => $login->identity->issuer, 'subject' => $login->identity->subject, 'name' => $text('name', 200), 'email' => $text('email', 254),
            'verified' => ($login->claims['email_verified'] ?? false) === true, 'passkey' => $login->passkey, 'at' => $login->authenticatedAt, 'id_token' => $login->idToken, 'seen' => Carbon::now()->getTimestamp()]);
    }

    /** @return array{issuer: string, subject: string, name: ?string, email: ?string, verified: bool, passkey: bool, at: int, id_token: string, seen: int}|null */
    public static function identity(Session $session): ?array
    {
        /** @var array{issuer: string, subject: string, name: ?string, email: ?string, verified: bool, passkey: bool, at: int, id_token: string, seen: int}|null $data */
        $data = $session->get(self::IDENTITY);

        return is_array($data) && Carbon::now()->getTimestamp() - $data['seen'] <= 1800 ? $data : null;
    }

    public static function forget(Session $session): void
    {
        $session->forget([self::SESSION, self::IDENTITY]);
    }

    /** Ablehnen geht auch ohne Anmeldung: Der Link genügt (EL4). */
    public function decline(Invitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            self::end($this->open((string) $invitation->id), Invitation::DECLINED);
            SecurityLog::step('ident.portal.invitation.declined', ['type' => 'invitation', 'id' => (string) $invitation->id], 'ok', (string) $invitation->organization_id, [], null, new Actor('guest'));
        });
    }

    /**
     * Annehmen (EL5, EL6): Konto nur bei Bedarf, Zugehörigkeit mit Quelle `invitation`. Wirksam wird sie sofort nur, wenn
     * der Anbieter genau die eingeladene Adresse verlässlich bestätigt; sonst bestätigt die Schule.
     *
     * @param  array{issuer: string, subject: string, name: ?string, email: ?string, verified: bool, passkey: bool, at: int, id_token: string, seen: int}  $identity
     * @return array{account: Account, confirmed: bool}
     */
    public function accept(Invitation $invitation, #[\SensitiveParameter] array $identity, string $notice): array
    {
        return DB::transaction(function () use ($invitation, $identity, $notice): array {
            $current = $this->open((string) $invitation->id);
            if ($current->organization->portal_enabled_at === null) {
                throw new ProblemException(409, 'invitation_closed', 'Diese Einladung ist nicht mehr offen.');
            }
            if (! hash_equals((string) $current->organization->privacy_notice_version, $notice)) {
                throw new ProblemException(409, 'notice_changed', 'Der Datenschutzhinweis der Schule hat sich geändert. Bitte die neue Fassung lesen und nochmals annehmen.');
            }
            $address = $current->email;
            $inviter = $current->invited_by === null ? null : Account::query()->find($current->invited_by);
            $account = Account::query()->where('issuer', $identity['issuer'])->where('subject', $identity['subject'])->first();
            if ($account !== null && (PortalRights::locked($account) || $this->assignments->isPupilOrGuardian($account))) {
                throw new ProblemException(403, 'invitation_refused', 'Mit diesem Konto lässt sich die Einladung nicht annehmen. Bitte bei der Schule melden.');
            }
            $account ??= Account::query()->create(['issuer' => $identity['issuer'], 'subject' => $identity['subject'], 'display_name' => $identity['name'], 'email' => $identity['email']]);
            // nur das Merkmal zur gespeicherten Adresse, für den Vergleich mit einer neuen Liste (#260)
            if (mb_strtolower((string) $account->email) === mb_strtolower((string) $identity['email']) && ($account->email_confirmed_at !== null) !== $identity['verified']) {
                $account->update(['email_confirmed_at' => $identity['verified'] ? now() : null]);
            }
            $membership = Membership::query()->where('account_id', $account->id)->where('organization_id', $current->organization_id)->lockForUpdate()->first();
            if ($membership !== null && $membership->status === Membership::REJECTED) {
                $membership->update(['status' => Membership::PROPOSED, 'org_role' => 'member', 'source' => 'invitation']);
            }
            $membership ??= Membership::query()->create(['account_id' => $account->id, 'organization_id' => $current->organization_id, 'status' => Membership::PROPOSED, 'org_role' => 'member', 'source' => 'invitation']);
            $match = match (true) {
                mb_strtolower((string) $identity['email']) !== (string) $address => Invitation::OTHER_ADDRESS,
                $identity['verified'] => Invitation::SAME_ADDRESS,
                default => Invitation::UNVERIFIED_ADDRESS,
            };
            $trusted = (bool) config('ident.portal.trust_verified_email') && $match === Invitation::SAME_ADDRESS;
            if ($membership->status === Membership::PROPOSED && $trusted && $inviter !== null && $inviter->id !== $account->id && ! PortalRights::locked($inviter)) {
                try {
                    $membership = $this->memberships->confirm($membership, $inviter, [], 'member');
                } catch (ProblemException) {
                    // die einladende Person verwaltet die Schule nicht mehr: Dann entscheidet die Schule wie bei jedem Vorschlag
                }
            }
            $current->forceFill(['notice_version' => $notice, 'address_match' => $match]);
            self::end($current, Invitation::ACCEPTED, $account);
            if ($trusted && $membership->status === Membership::CONFIRMED && $inviter !== null) {
                $this->grantNoted($current, $account, $inviter);
            }
            SecurityLog::step('ident.portal.invitation.accepted', ['type' => 'invitation', 'id' => (string) $current->id], 'ok', (string) $current->organization_id,
                ['membership_id' => $membership->id, 'confirmed' => $membership->status === Membership::CONFIRMED, 'notice_version' => $notice, 'address' => $match], null, new Actor('person', (string) $account->id));

            return ['account' => $account, 'confirmed' => $membership->status === Membership::CONFIRMED];
        });
    }

    /**
     * Vorgemerkte Rolle nach der Annahme vergeben (#257, EL2), im Namen der einladenden Person und nur, wenn sie das jetzt noch darf.
     * Ist die Rolle inzwischen heikler geworden, entsteht ein Antrag. Geht es nicht, bleibt der Vermerk, und die Schule entscheidet.
     */
    private function grantNoted(Invitation $invitation, Account $account, Account $inviter): void
    {
        $organization = $invitation->organization;
        $role = $invitation->noted_role;
        if ($role === null || $inviter->id === $account->id || ! in_array(AccessAdministration::ASSIGNMENTS_CREATE, $this->rights->of($inviter, $organization), true)
            || ! $this->roles->offered($role, (string) $organization->id) || self::holds($account, $role, (string) $organization->id)) {
            return;
        }
        try {
            $assignment = $this->assignments->request($organization, $account, $role, ['organization' => (string) $organization->id], PortalDates::from(null), null, null, $inviter,
                PortalContext::reference(), PortalOperators::SCHOOL, ! $this->roles->isNotable($role, (string) $organization->id));
        } catch (ProblemException) {
            return;
        }
        $invitation->forceFill(['noted_role' => null])->save();
        SecurityLog::step($assignment->state === RoleAssignment::REQUESTED ? 'ident.portal.assignment.requested' : 'ident.portal.assignment.granted', ['type' => 'assignment', 'id' => (string) $assignment->id], 'ok',
            (string) $organization->id, ['role' => $role, 'account_id' => $account->id, 'scopes' => ['organization'], 'invitation_id' => $invitation->id], null, new Actor('admin', (string) $inviter->id));
    }

    /** Angenommene Einladung dieser Person, deren vorgemerkte Rolle noch nicht vergeben ist */
    public static function noted(string $organizationId, string $accountId): ?Invitation
    {
        $invitation = Invitation::query()->where('organization_id', $organizationId)->where('accepted_by', $accountId)->where('state', Invitation::ACCEPTED)->latest('decided_at')->first();

        return $invitation?->noted_role === null || self::holds($accountId, $invitation->noted_role, $organizationId) ? null : $invitation;
    }

    private static function holds(Account|string $account, string $role, string $organizationId): bool
    {
        return RoleAssignment::query()->where('organization_id', $organizationId)->where('account_id', $account instanceof Account ? $account->id : $account)->where('function_role', $role)
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', Carbon::now()))->exists();
    }

    /**
     * Stündlich: abgelaufene Einladungen verfallen, beendete nach {@see KEEP_DAYS} Tagen löschen (EL9).
     *
     * @return array{expired: int, deleted: int}
     */
    public function maintain(): array
    {
        $expired = 0;
        foreach (Invitation::query()->where('state', Invitation::OPEN)->where('expires_at', '<=', Carbon::now())->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$expired): void {
                $current = Invitation::query()->whereKey($id)->where('state', Invitation::OPEN)->lockForUpdate()->first();
                if ($current !== null) {
                    self::expire($current);
                    $expired++;
                }
            });
        }

        return ['expired' => $expired, 'deleted' => (int) Invitation::query()->where('decided_at', '<', Carbon::now()->subDays(self::KEEP_DAYS))->delete()];
    }

    private function open(string $id): Invitation
    {
        return Invitation::query()->whereKey($id)->where('state', Invitation::OPEN)->where('expires_at', '>', Carbon::now())->lockForUpdate()->first()
            ?? throw new ProblemException(409, 'invitation_closed', 'Diese Einladung ist nicht mehr offen.');
    }

    private static function expire(Invitation $invitation): void
    {
        self::end($invitation, Invitation::EXPIRED);
        SecurityLog::step('ident.portal.invitation.expired', ['type' => 'invitation', 'id' => (string) $invitation->id], 'ok', (string) $invitation->organization_id, [], null, new Actor('system'));
    }

    private static function end(Invitation $invitation, string $state, ?Account $account = null): void
    {
        $invitation->forceFill(['state' => $state, 'decided_at' => Carbon::now(), 'accepted_by' => $account?->id, 'email' => null, 'email_hash' => null, 'token_hash' => null,
            // ohne Annahme verfällt auch die vorgemerkte Rolle (#257)
            'noted_role' => $state === Invitation::ACCEPTED ? $invitation->noted_role : null])->save();
    }

    private static function hash(Organization $organization, string $email): string
    {
        return PseudonymousKey::of('ident-invitation', $organization->id.'|'.$email);
    }
}
