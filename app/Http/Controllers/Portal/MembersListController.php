<?php

namespace App\Http\Controllers\Portal;

use App\Membership\ListComparison;
use App\Models\Account;
use App\Models\Membership;
use App\Models\MembershipRemoval;
use App\Portal\PortalDates;
use App\Portal\PortalMail;
use Closure;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Neue Liste vergleichen und Ausgetretene entziehen (#260, KONZEPT-IDENT SL4). Die Liste steht nur in dieser Anfrage, nie in der Sitzung oder im Protokoll. */
final class MembersListController extends PortalController
{
    private const MAX = 2000;

    public function index(): Response
    {
        return $this->page(null);
    }

    /** Antwort ohne Weiterleitung: So steht das Ergebnis nie in der Sitzung. */
    public function compare(Request $request, ListComparison $comparison): Response
    {
        $data = $request->validate(['addresses' => ['required', 'array', 'min:1', 'max:'.self::MAX], 'addresses.*' => ['nullable', 'string', 'max:300']],
            ['addresses.required' => 'Bitte eine Liste mit E-Mail-Adressen angeben.', 'addresses.max' => 'Höchstens '.self::MAX.' Adressen auf einmal.']);
        $result = $comparison->compare($this->context->organization(), array_values(array_filter($data['addresses'], is_string(...))));
        $this->context->record('members_list.compared', null, ['matched' => $result['matched'], 'missing' => count($result['missing']), 'incomparable' => count($result['incomparable'])]);

        return $this->page(['matched' => $result['matched'], 'unknown' => $result['unknown'], 'invalid' => $result['invalid'],
            'missing' => $this->people($result['missing']), 'incomparable' => $this->people($result['incomparable'])]);
    }

    public function remove(Request $request, ListComparison $comparison): RedirectResponse
    {
        $data = $request->validate(['members' => ['required', 'array', 'min:1', 'max:'.self::MAX], 'members.*' => ['uuid']], ['members.required' => 'Bitte mindestens eine Person wählen.']);

        return $this->attempt('members_list.remove', function () use ($data, $comparison): string {
            $result = $this->recorded(fn (): array => $comparison->remove($this->context->organization(), $this->context->account(), array_values($data['members'])));
            if ($result['removal']->state === MembershipRemoval::REQUESTED) {
                $this->context->record('members_list.requested', $this->target($result['removal']), ['people' => $result['removal']->people]);

                return 'Der Entzug ist beantragt. Mehr als '.ListComparison::ALONE.' Personen in 24 Stunden bestätigt eine zweite Person.';
            }

            return $this->done($result);
        });
    }

    public function decide(string $removal, string $action, ListComparison $comparison): RedirectResponse
    {
        $current = $this->own(MembershipRemoval::class, $removal);

        return $this->attempt("members_list.{$action}", function () use ($current, $action, $comparison): string {
            $account = $this->context->account();
            if (! $this->context->can(AccessAdministration::APPROVALS_APPROVE) && ! ($action === 'reject' && $current->requested_by === $account->id)) {
                throw new ProblemException(403, 'portal_missing_right', 'Für diesen Schritt fehlt Ihnen das Recht.');
            }
            if ($action === 'reject') {
                $comparison->reject($current, $account);
                $this->context->record('members_list.rejected', $this->target($current), ['people' => $current->people]);

                return 'Antrag abgelehnt bzw. zurückgezogen. Niemand wurde entzogen.';
            }

            return $this->done($this->recorded(fn (): array => $comparison->approve($current, $account)));
        });
    }

    /**
     * Entzug und Eintrag je Person im Protokoll gehören zusammen.
     *
     * @param  Closure(): array{removal: MembershipRemoval, removed: list<Membership>, kept: int}  $step
     * @return array{removal: MembershipRemoval, removed: list<Membership>, kept: int}
     */
    private function recorded(Closure $step): array
    {
        return DB::transaction(function () use ($step): array {
            $result = $step();
            foreach ($result['removed'] as $membership) {
                $this->context->record('member.revoked', ['type' => 'membership', 'id' => (string) $membership->id], ['account_id' => $membership->account_id, 'removal_id' => $result['removal']->id]);
            }

            return $result;
        });
    }

    /** @param  array{removal: MembershipRemoval, removed: list<Membership>, kept: int}  $result */
    private function done(array $result): string
    {
        $missed = PortalMail::revoked($this->context->organization(), array_map(fn (Membership $m): ?Account => $m->account, $result['removed']));
        $count = count($result['removed']);

        return ($count === 1 ? 'Eine Zugehörigkeit ist entzogen.' : "{$count} Zugehörigkeiten sind entzogen.")
            .($result['kept'] > 0 ? ' Die letzte Admin-Person oder genehmigende Stelle bleibt.' : '')
            .($missed > 0 ? " {$missed} Mitteilungen per Mail gingen nicht weg. Bitte informieren Sie diese Personen selbst." : '');
    }

    /** @return array{type: string, id: string} */
    private function target(MembershipRemoval $removal): array
    {
        return ['type' => 'membership_removal', 'id' => (string) $removal->id];
    }

    /** @param  array<string, mixed>|null  $result */
    private function page(?array $result): Response
    {
        $comparison = app(ListComparison::class);
        $own = $this->context->account()->id;
        $open = MembershipRemoval::query()->where('organization_id', $this->context->organizationId())->where('state', MembershipRemoval::REQUESTED)->orderBy('created_at')->get();

        return Inertia::render('school/members-list', ['result' => $result, 'maxRows' => self::MAX, 'alone' => ListComparison::ALONE,
            'open' => $open->map(fn (MembershipRemoval $r): array => ['id' => $r->id, 'requested_by' => $this->actor($r->requested_by), 'requested_at' => PortalDates::show($r->created_at), 'own' => $r->requested_by === $own,
                'may' => $this->context->can(AccessAdministration::APPROVALS_APPROVE), 'people' => $this->people($comparison->chosen($this->context->organizationId(), $r->membership_ids)->all())])->all()]);
    }

    /**
     * Nur Name und, bei Gleichnamigen, die Adresse (VS10).
     *
     * @param  array<array-key, Membership>  $memberships
     * @return list<array{id: string, name: string, login: string, email: ?string, self: bool}>
     */
    private function people(array $memberships): array
    {
        $names = array_count_values(array_map(fn (Membership $m): string => self::name($m->account), $memberships));
        $rows = array_map(fn (Membership $m): array => ['id' => $m->id, 'name' => $name = self::name($m->account), 'login' => self::login($m->account),
            'email' => $names[$name] > 1 ? $m->account?->email : null, 'self' => $m->account_id === $this->context->account()->id], array_values($memberships));
        usort($rows, fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $rows;
    }
}
