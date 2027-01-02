<?php

namespace App\Access;

use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\Transition;
use App\Models\TransitionClaim;
use App\Models\TransitionTransfer;
use App\Portal\PortalDates;
use App\Portal\PortalOperators;
use App\Portal\PortalRights;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Übergabe der bestätigten Auswahl aus der Registry (#37; KONZEPT-IDENT §3d UT5, UT6, UT14, UT16, IA13 b bis d). Alles, was
 * die Registry nennt, gilt als ungeprüft: Zuweisungen entstehen erst, wenn eine berechtigte Person sie auf der Seite von
 * Ident mit frischem Passkey bestätigt, je Eintrag nach allen Regeln der Vergabe. Ein Eintrag, der eine Prüfung nicht
 * besteht, erzeugt nichts; nach aussen steht nie, warum.
 *
 * Die Vorschau der Seite ist derselbe Ablauf, danach zurückgerollt: So zeigt sie genau, was entstehen würde.
 *
 * @phpstan-type Entry array{function_role: string, scope: array<string, string>, sending_organization: string, valid_until: string, sub?: string, claim_id?: string, anchor_organization_id?: string}
 * @phpstan-type Row array{index: int, name: ?string, role: string, until: string, mark: string, lead: bool, single: bool, bound: bool, coded: bool, possible: bool, refusable: bool, replaced: list<string>, assignment: ?RoleAssignment}
 */
final class TransitionTransfers
{
    /** So lange wartet eine Übergabe auf die Bestätigung (IA13). */
    public const MINUTES = 10;

    /** Höchstens so viele gültige Zuweisungen je Übertritt (IA13). */
    public const MAX = 1000;

    /** Leitung einer abgebenden Schulverwaltung: nur sie gilt für eine ganze abgebende Schulgemeinde (UT6). */
    public const LEAD = 'transition.administration_head';

    /** Höchstens so viele Leitungen je abgebende Schulgemeinde und Übertritt (UT6). */
    public const LEADS = 3;

    public function __construct(private readonly RoleAssignments $assignments, private readonly OrganizationAccess $access) {}

    /**
     * Übergabe vorhalten. Je Instanz und Übertritt gibt es höchstens eine: Eine neue ersetzt die bisherige.
     *
     * @param  list<Entry>  $entries  geprüft nach `spec/v2/transition-assignments-request`
     * @return array{outcome: 'accepted'|'unchanged'|'conflict'|'not_found', transfer: ?TransitionTransfer}
     */
    public function receive(string $transitionId, string $organizationId, string $instanceId, string $nonce, array $entries): array
    {
        return DB::transaction(function () use ($transitionId, $organizationId, $instanceId, $nonce, $entries): array {
            if (TransitionClaims::lock($transitionId, $organizationId) === null) {
                return ['outcome' => 'not_found', 'transfer' => null];
            }
            $current = TransitionTransfer::query()->where('transition_id', $transitionId)->where('instance_id', $instanceId)->lockForUpdate()->first();
            if ($current !== null && $current->expires_at > Carbon::now() && hash_equals($current->nonce, $nonce)) {
                return $current->entries == $entries ? ['outcome' => 'unchanged', 'transfer' => $current] : ['outcome' => 'conflict', 'transfer' => null];
            }
            $current?->delete();
            $transfer = TransitionTransfer::query()->create(['transition_id' => $transitionId, 'instance_id' => $instanceId, 'nonce' => $nonce,
                'entries' => $entries, 'expires_at' => Carbon::now()->addMinutes(self::MINUTES)->startOfSecond()]);

            return ['outcome' => 'accepted', 'transfer' => $transfer];
        }, 3);
    }

    /** Übergabe, die noch auf die Bestätigung wartet; die Instanz ist aktiv und der Schule weiterhin zugeordnet. */
    public function find(string $id): ?TransitionTransfer
    {
        $transfer = TransitionTransfer::query()->whereKey($id)->where('expires_at', '>', Carbon::now())
            ->whereHas('transition', fn (Builder $q) => $q->where('state', Transition::OPEN))
            ->whereHas('instance', fn (Builder $q) => $q->whereHas('serviceAccount', fn (Builder $s) => $s->where('status', 'active'))->whereHas('module', fn (Builder $m) => $m->where('active', true)))
            ->with(['transition.organization', 'instance.module'])->first();

        return $transfer !== null && in_array(strtolower($transfer->transition->organization_id), array_map(strtolower(...), $transfer->instance->organizationIds()), true) ? $transfer : null;
    }

    /** Ende des Tokens oder der Instanz: Ihre offenen Übergaben gelten nicht mehr (IA13). */
    public static function dropInstance(string $instanceId): void
    {
        TransitionTransfer::query()->where('instance_id', $instanceId)->delete();
    }

    /**
     * Was bei einer Bestätigung durch dieses Konto entstünde.
     *
     * @return list<Row>
     */
    public function preview(TransitionTransfer $transfer, Account $actor): array
    {
        $rows = [];
        try {
            DB::transaction(function () use ($transfer, $actor, &$rows): void {
                $rows = $this->apply($transfer, $actor, null, 'portal/vorschau');
                throw new RuntimeException('preview');   // nichts davon bleibt
            });
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'preview') {
                throw $e;
            }
        }

        return $rows;
    }

    /**
     * Bestätigen: Die Übergabe ist danach weg, auch wenn nichts entstand.
     *
     * @param  list<int>  $selected  Einträge, die die Person nicht entfernt hat
     * @param  array<int, string>  $shown  Eintrag → {@see seen()}, wie ihn die Seite gezeigt hat; andere entstehen nie
     * @return list<Row>
     */
    public function confirm(TransitionTransfer $transfer, Account $actor, array $selected, array $shown, string $order): array
    {
        return DB::transaction(function () use ($transfer, $actor, $selected, $shown, $order): array {
            $rows = $this->apply($transfer, $actor, $selected, $order, $shown);
            TransitionTransfer::query()->whereKey($transfer->id)->delete();

            return $rows;
        }, 3);
    }

    /** Abbrechen: Die Übergabe endet, Einlösecodes bleiben gültig. */
    public function cancel(TransitionTransfer $transfer): void
    {
        TransitionTransfer::query()->whereKey($transfer->id)->delete();
    }

    /**
     * Gültige Zuweisungen aus Übergaben dieses Übertritts (IA13 c).
     *
     * @return list<RoleAssignment>
     */
    public function valid(Transition $transition): array
    {
        return array_values($this->assignments->current($this->handedOver($transition)->where('state', RoleAssignment::ACTIVE), Carbon::now())
            ->with('account')->orderBy('id')->limit(self::MAX)->get()->all());
    }

    /** Eine einzelne Zuweisung aus einer Übergabe sofort beenden (UT16); null, wenn es sie nicht (mehr) gibt. */
    public function end(Transition $transition, string $assignmentId, string $order): ?RoleAssignment
    {
        return DB::transaction(function () use ($transition, $assignmentId, $order): ?RoleAssignment {
            if (TransitionClaims::lock($transition->id) === null) {
                return null;
            }
            $assignment = $this->handedOver($transition)->whereKey($assignmentId)->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
                ->where('valid_until', '>', Carbon::now())->lockForUpdate()->first();
            if ($assignment !== null) {
                $this->assignments->endOne($assignment, $order, Transitions::OPERATOR);
            }

            return $assignment;
        }, 3);
    }

    /**
     * Zuweisung ohne Bindung erneuern (UT17): Ident prüft dasselbe wie bei der Bestätigung (UT14), auch was die Registry seither
     * gemeldet und freigegeben hat. Scheitert etwas, bleibt das bisherige Ende.
     */
    public function renew(RoleAssignment $assignment, Account $by, string $order, string $operator): RoleAssignment
    {
        return DB::transaction(function () use ($assignment, $by, $order, $operator): RoleAssignment {
            $renewed = $this->assignments->renewUnbound($assignment, $by, $order, $operator);   // sperrt Zuordnung, Zugehörigkeiten, Übertritt und Zuweisung
            try {
                $transition = Transition::query()->findOrFail($renewed->scopes['transition']);
                $module = ConnectedModule::query()->where('module_key', Transitions::MODULE)->where('active', true)->first();
                $connected = $module !== null && ModuleInstance::query()->where('module_id', $module->id)->whereHas('serviceAccount', fn (Builder $q) => $q->where('status', 'active'))->get()
                    ->contains(fn (ModuleInstance $i): bool => in_array(strtolower($renewed->organization_id), array_map(strtolower(...), $i->organizationIds()), true));
                if (! $connected || trim((string) $renewed->account->display_name) === ''
                    || ($renewed->transition_sending_id !== null && ! in_array($renewed->transition_sending_id, $transition->sending_organizations, true))) {
                    $this->refuse();
                }
                $this->assertRole($this->access->for($module, (string) $renewed->organization_id) ?? [], $renewed->function_role, (string) array_key_first(array_diff_key($renewed->scopes, ['transition' => true])));
            } catch (ProblemException) {
                throw new ProblemException(422, 'not_renewable', RoleAssignments::NOT_RENEWABLE);
            }

            return $renewed;
        });
    }

    /** Kennzeichen einer bestehenden Zuweisung, gleich wie auf der Seite der Bestätigung. */
    public static function markOf(RoleAssignment $assignment): ?string
    {
        $value = $assignment->transition_claim_id ?? array_values(array_diff_key($assignment->scopes, ['transition' => true]))[0] ?? null;

        return $value === null || ! isset($assignment->scopes['transition']) ? null : self::mark($assignment->scopes['transition'], $value);
    }

    /**
     * Kurzes Kennzeichen gegen Verwechslung, wie es auch die Registry zeigt (UT16, SP23). Kein Geheimnis, kein Nachweis.
     */
    public static function mark(string $transitionId, string $value): string
    {
        $bits = '';
        foreach (str_split(substr(hash('sha256', "eduksx-transition-check:v1:{$transitionId}:{$value}", true), 0, 5)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $text = implode('', array_map(fn (string $group): string => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[(int) bindec($group)], str_split($bits, 5)));

        return substr($text, 0, 4).'-'.substr($text, 4);
    }

    /**
     * Was die Person zu einem Eintrag gesehen hat: wessen Namen und welche Zuweisungen er ersetzt.
     *
     * @param  list<string>  $replaced
     */
    public static function seen(string $accountId, array $replaced): string
    {
        sort($replaced);

        return hash('sha256', implode('|', [$accountId, ...$replaced]));
    }

    /** @return Builder<RoleAssignment> */
    private function handedOver(Transition $transition): Builder
    {
        return RoleAssignment::query()->where('organization_id', $transition->organization_id)->where('scopes->transition', $transition->id)->whereNotNull('transition_sending_id');
    }

    /**
     * @param  list<int>|null  $selected  null = alle (Vorschau)
     * @param  array<int, string>|null  $shown  null = ohne Einschränkung (Vorschau)
     * @return list<Row>
     */
    private function apply(TransitionTransfer $transfer, Account $actor, ?array $selected, string $order, ?array $shown = null): array
    {
        $this->assignments->holdConfiguration();
        $transition = TransitionClaims::lock($transfer->transition_id);
        $current = TransitionTransfer::query()->whereKey($transfer->id)->where('expires_at', '>', Carbon::now())->lockForUpdate()->first();
        if ($transition === null || $current === null) {
            throw new ProblemException(409, 'transfer_closed', 'Diese Übergabe gilt nicht mehr. Bitte in der Registry neu beginnen.');
        }
        $organization = Organization::query()->findOrFail($transition->organization_id);
        $access = $this->access->for($transfer->instance->module, (string) $organization->id) ?? [];
        $entries = array_filter($current->entries, fn (int $index): bool => $selected === null || in_array($index, $selected, true), ARRAY_FILTER_USE_KEY);
        $claims = TransitionClaim::query()->where('transition_id', $transition->id)->whereIn('claim_id', array_column($entries, 'claim_id'))
            ->where('state', TransitionClaim::REDEEMED)->where('expires_at', '>', Carbon::now())->orderBy('id')->lockForUpdate()->with('account')->get()->keyBy('claim_id');
        $accounts = Account::query()->where('issuer', (string) config('ident.issuer'))->whereIn('subject', array_column($entries, 'sub'))->get()->keyBy('subject');
        // zuerst alle Zugehörigkeiten, dann die Zuweisungen: gleiche Reihenfolge wie beim Austritt, sonst droht eine Verklemmung
        Membership::query()->whereIn('organization_id', array_unique([$organization->id, ...array_column($entries, 'anchor_organization_id')]))
            ->whereIn('account_id', array_filter([...$accounts->modelKeys(), ...$claims->pluck('account_id')->all()]))->orderBy('id')->lockForUpdate()->get();
        $open = RoleAssignment::query()->where('organization_id', $organization->id)->where('scopes->transition', $transition->id)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->where('valid_until', '>', Carbon::now())->orderBy('id')->lockForUpdate()->get();
        $rows = [];
        $made = [];
        foreach ($entries as $index => $entry) {
            $claim = isset($entry['claim_id']) ? $claims[$entry['claim_id']] ?? null : null;
            $account = isset($entry['claim_id']) ? $claim?->account : $accounts[$entry['sub'] ?? ''] ?? null;
            $assignment = null;
            $same = new Collection;
            if ($account !== null) {
                $scopes = ['transition' => $transition->id, ...$entry['scope']];
                $same = $open->filter(fn (RoleAssignment $a): bool => $a->account_id === $account->id && $a->function_role === $entry['function_role'] && $a->scopes == $scopes);
                try {
                    if ($shown !== null && ($shown[$index] ?? null) !== self::seen((string) $account->id, array_values($same->modelKeys()))) {
                        $this->refuse();   // anderes Konto, oder eine Ersetzung, die nicht auf der Seite stand
                    }
                    if ($same->contains(fn (RoleAssignment $a): bool => in_array($a->id, $made, true))) {
                        $this->refuse();   // zweimal derselbe Eintrag
                    }
                    // eigener Sicherungspunkt: Ein abgewiesener Eintrag nimmt die übrigen nicht mit
                    $assignment = DB::transaction(fn (): RoleAssignment => $this->grant($transition, $organization, $access, $entry, $account, $actor, $current->id, $order, $same, $open));
                    $open = $open->whereNotIn('id', $same->modelKeys())->push($assignment);
                    $made[] = $assignment->id;
                } catch (ProblemException) {
                    // nach aussen ohne Grund (UT14)
                }
            }
            $claim?->spend();   // bestätigt oder abgewiesen: verbraucht (IA13)
            $rows[] = ['index' => $index, 'name' => $assignment === null ? null : trim((string) $account->display_name), 'role' => $entry['function_role'],
                'until' => $assignment === null ? $entry['valid_until'] : PortalDates::lastDay($assignment->valid_until) ?? $entry['valid_until'], 'mark' => self::mark($transition->id, $entry['claim_id'] ?? (string) array_values($entry['scope'])[0]),
                'lead' => $entry['function_role'] === self::LEAD, 'single' => isset($entry['scope']['transition_case']), 'bound' => isset($entry['anchor_organization_id']), 'coded' => isset($entry['claim_id']), 'possible' => $assignment !== null, 'refusable' => $assignment === null && $claim !== null,
                'replaced' => $assignment === null ? [] : array_values($same->modelKeys()), 'assignment' => $assignment];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $access  freigegebenes Manifest der Registry für die Schule
     * @param  Entry  $entry
     * @param  Collection<int, RoleAssignment>  $same  gleiche Rolle mit gleichem Geltungsbereich derselben Person
     * @param  Collection<int, RoleAssignment>  $open  alle gültigen Zuweisungen des Übertritts
     */
    private function grant(Transition $transition, Organization $organization, array $access, array $entry, Account $account, Account $actor, string $transferId, string $order, Collection $same, Collection $open): RoleAssignment
    {
        $role = $entry['function_role'];
        $type = (string) array_key_first($entry['scope']);
        $this->assertRole($access, $role, $type);
        if ($account->id === $actor->id || trim((string) $account->display_name) === '' || PortalRights::locked($account)) {
            $this->refuse();
        }
        if (! in_array($entry['sending_organization'], $transition->sending_organizations, true)
            || ($type === 'sending_organization' && (! isset($entry['claim_id']) || $entry['scope'][$type] !== $entry['sending_organization']))) {
            $this->refuse();
        }
        $anchor = isset($entry['anchor_organization_id']) ? Organization::query()->find($entry['anchor_organization_id']) ?? $this->refuse() : null;
        // eigene Schulgemeinde (UT5) oder keine Angabe: Die Person gehört zur aufnehmenden Schule. Ohne abgebende Schule in Ident
        // genügt nur ein eingelöster Code.
        $sending = match (true) {
            $anchor !== null && $anchor->id === $organization->id => null,
            $anchor !== null => SendingSchool::in($anchor),
            default => isset($entry['claim_id']) ? SendingSchool::notInIdent() : null,
        };
        $scopes = ['transition' => $transition->id, ...$entry['scope']];
        $until = PortalDates::until($entry['valid_until']) ?? $this->refuse();
        if ($sending !== null && $sending->organization === null) {
            if ($until > $transition->latestEnd()) {
                $this->refuse();   // ein falsches Ende wird nicht still gekürzt (UT8)
            }
            $until = min($until, SendingSchool::unboundEnd()->toDateTimeImmutable());   // ohne Bindung höchstens 90 Tage (UT17)
        }
        // dieselbe Rolle nochmals übergeben: Die neue Bestätigung ersetzt die bisherige, eine ausgesetzte hebt sie nie auf
        if ($same->contains(fn (RoleAssignment $a): bool => $a->state === RoleAssignment::SUSPENDED)) {
            $this->refuse();
        }
        $others = $open->whereNotIn('id', $same->modelKeys());
        if ($others->count() >= self::MAX || ($role === self::LEAD
            && $others->filter(fn (RoleAssignment $a): bool => $a->function_role === self::LEAD && ($a->scopes['sending_organization'] ?? null) === $entry['sending_organization'])->count() >= self::LEADS)) {
            $this->refuse();
        }
        foreach ($same as $previous) {
            // auf einer Kopie: Rollt der Eintrag zurück, stimmt die geladene Zuweisung weiterhin mit der Datenbank überein
            $this->assignments->endOne(clone $previous, $order, PortalOperators::SCHOOL);
        }
        $assignment = $this->assignments->request($organization, $account, $role, $scopes, Carbon::now()->toDateTimeImmutable(), $until,
            "registry/{$transferId}", $actor, $order, PortalOperators::SCHOOL, sending: $sending);
        if ($assignment->state !== RoleAssignment::ACTIVE) {
            $this->refuse();   // braucht eine zweite Person: über diesen Weg nie (UT14, Nachtrag)
        }
        $assignment->forceFill(['transition_sending_id' => $entry['sending_organization'], 'transition_claim_id' => $entry['claim_id'] ?? null])->save();

        return $assignment;
    }

    /**
     * Nur Funktionsrollen des Übertritts, denen die Registry eine Modulrolle zuordnet, und nur, wenn jedes Recht daraus den
     * Geltungsbereich führt und keines eine zweite Person verlangt (UT14).
     *
     * @param  array<string, mixed>  $access
     */
    private function assertRole(array $access, string $role, string $type): void
    {
        if (! RoleCatalog::has($role) || ! RoleCatalog::isAssignable($role) || ! Transitions::isRole($role) || ($role === self::LEAD) !== ($type === 'sending_organization')) {
            $this->refuse();
        }
        $given = [];
        foreach (CustomRole::sources($role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
            $given = [...$given, ...(array) ($access['function_roles'][$source] ?? [])];
        }
        $abilities = [];
        foreach ($given as $moduleRole) {
            $abilities = [...$abilities, ...(array) ($access['roles'][$moduleRole] ?? [])];
        }
        if ($abilities === []) {
            $this->refuse();
        }
        foreach ($abilities as $ability) {
            $definition = (array) ($access['abilities'][$ability] ?? []);
            if (! in_array($type, (array) ($definition['scope_types'] ?? []), true) || ($definition['sensitive'] ?? false) || ($definition['approval'] ?? false)) {
                $this->refuse();
            }
        }
    }

    private function refuse(): never
    {
        throw new ProblemException(422, 'invalid_assignment', 'Dieser Eintrag lässt sich nicht bestätigen.');
    }
}
