<?php

namespace App\Membership;

use App\Models\Account;
use App\Models\Membership;
use App\Models\MembershipRemoval;
use App\Models\Organization;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Neue Liste der Schule mit den Zugehörigkeiten vergleichen (#260, KONZEPT-IDENT SL4). Wer fehlt, ist nur ein Vorschlag; entzogen
 * wird erst mit der Bestätigung, ab mehr als {@see ALONE} Personen mit einer zweiten Person. Die Liste wird nie gespeichert.
 */
final class ListComparison
{
    /** So viele Personen entzieht eine Person allein, gezählt über 24 Stunden: Sonst liesse sich die Grenze mit kleinen Schritten umgehen. */
    public const ALONE = 5;

    /** Ein offener Antrag verfällt, ein entschiedener fällt weg. */
    public const OPEN_DAYS = 14;

    public const KEEP_DAYS = 30;

    public function __construct(private readonly Memberships $memberships) {}

    /**
     * @param  list<string>  $addresses
     * @return array{matched: int, unknown: int, invalid: int, missing: list<Membership>, incomparable: list<Membership>}
     */
    public function compare(Organization $organization, array $addresses): array
    {
        $list = [];
        $invalid = 0;
        foreach ($addresses as $address) {
            $address = mb_strtolower(trim($address));
            if ($address === '') {
                continue;
            }
            filter_var($address, FILTER_VALIDATE_EMAIL) === false ? $invalid++ : $list[$address] = true;
        }
        $missing = [];
        $incomparable = [];
        $matched = 0;
        $found = [];   // zwei Konten können dieselbe Adresse tragen: beide stehen dann auf der Liste
        foreach (Membership::query()->where('organization_id', $organization->id)->where('status', Membership::CONFIRMED)->with('account')->get() as $membership) {
            if (! self::comparable($membership)) {
                $incomparable[] = $membership;
            } elseif (isset($list[$address = mb_strtolower((string) $membership->account?->email)])) {
                $matched++;
                $found[$address] = true;
            } else {
                $missing[] = $membership;
            }
        }

        return ['matched' => $matched, 'unknown' => count(array_diff_key($list, $found)), 'invalid' => $invalid, 'missing' => $missing, 'incomparable' => $incomparable];
    }

    /** Nur mit einer vom Anbieter bestätigten Adresse; nie Zugehörigkeiten aus Edulog oder aus einem Abgleich. */
    public static function comparable(Membership $membership): bool
    {
        return in_array($membership->source, ['invitation', 'manual'], true) && $membership->account !== null && $membership->account->edulog_tech_id === null
            && $membership->account->email !== null && $membership->account->email_confirmed_at !== null;
    }

    /**
     * Ausgewählte Personen entziehen oder, bei zu vielen, den Entzug beantragen.
     *
     * @param  list<string>  $ids  Zugehörigkeiten
     * @return array{removal: MembershipRemoval, removed: list<Membership>, kept: int}
     */
    public function remove(Organization $organization, Account $by, array $ids): array
    {
        return DB::transaction(function () use ($organization, $by, $ids): array {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // die Grenze gilt auch bei zwei Schritten gleichzeitig
            $chosen = $this->chosen((string) $organization->id, $ids);
            if ($chosen->count() !== count(array_unique($ids)) || $chosen->isEmpty()) {
                throw new ProblemException(409, 'selection_changed', 'Der Stand hat sich geändert. Bitte die Liste nochmals vergleichen.');
            }
            if ($chosen->contains(fn (Membership $m): bool => $m->account_id === $by->id)) {
                throw new ProblemException(403, 'own_membership', 'Die eigene Zugehörigkeit beendet eine andere Person.');
            }
            $chosen->each(fn (Membership $m) => $this->memberships->assertAdminOf($m, $by));
            $before = (int) MembershipRemoval::query()->where('organization_id', $organization->id)->where('state', MembershipRemoval::DONE)->where('requested_by', '!=', null)
                ->whereColumn('requested_by', 'decided_by')->where('decided_at', '>', Carbon::now()->subDay())->sum('people');
            $alone = $before + $chosen->count() <= self::ALONE;
            if (! $alone && MembershipRemoval::query()->where('organization_id', $organization->id)->where('state', MembershipRemoval::REQUESTED)->exists()) {
                throw new ProblemException(409, 'removal_open', 'Ein Antrag auf Entzug ist schon offen. Bitte zuerst entscheiden lassen oder zurückziehen.');
            }
            $removal = MembershipRemoval::query()->create(['organization_id' => $organization->id, 'state' => MembershipRemoval::REQUESTED, 'people' => $chosen->count(),
                'membership_ids' => $chosen->pluck('id')->values()->all(), 'requested_by' => $by->id]);

            return $alone ? $this->apply($removal, $chosen, $by) : ['removal' => $removal, 'removed' => [], 'kept' => 0];
        });
    }

    /**
     * Zweite Person bestätigt den Antrag.
     *
     * @return array{removal: MembershipRemoval, removed: list<Membership>, kept: int}
     */
    public function approve(MembershipRemoval $removal, Account $by): array
    {
        return DB::transaction(function () use ($removal, $by): array {
            // gleiche Sperre wie in remove(): Zwei Schritte gleichzeitig dürfen nicht beide letzten Admin-Personen treffen (E48)
            Organization::query()->whereKey($removal->organization_id)->lockForUpdate()->first();
            $current = $this->open($removal);
            if ($current->requested_by === null || $current->requested_by === $by->id) {
                throw new ProblemException(403, 'second_person', $current->requested_by === null ? 'Das beantragende Konto gibt es nicht mehr. Bitte den Antrag ablehnen und neu stellen.' : 'Den eigenen Antrag bestätigt eine andere Person.');
            }
            $chosen = $this->chosen((string) $current->organization_id, $current->membership_ids);
            if ($chosen->contains(fn (Membership $m): bool => $m->account_id === $by->id)) {
                throw new ProblemException(403, 'own_membership', 'Sie stehen selbst auf diesem Antrag. Eine andere Person muss entscheiden.');
            }

            return $this->apply($current, $chosen, $by);
        });
    }

    /** Ablehnen oder, als beantragende Person, zurückziehen */
    public function reject(MembershipRemoval $removal, Account $by): void
    {
        DB::transaction(fn () => $this->open($removal)->update(['state' => MembershipRemoval::REJECTED, 'membership_ids' => [], 'decided_by' => $by->id, 'decided_at' => Carbon::now()]));
    }

    /** @return array{expired: int, deleted: int} */
    public function maintain(): array
    {
        $expired = 0;
        foreach (MembershipRemoval::query()->where('state', MembershipRemoval::REQUESTED)->where('created_at', '<=', Carbon::now()->subDays(self::OPEN_DAYS))->get() as $removal) {
            $removal->update(['state' => MembershipRemoval::EXPIRED, 'membership_ids' => [], 'decided_at' => Carbon::now()]);
            $expired++;
        }

        return ['expired' => $expired, 'deleted' => (int) MembershipRemoval::query()->where('decided_at', '<', Carbon::now()->subDays(self::KEEP_DAYS))->delete()];
    }

    /**
     * @param  array<array-key, string>  $ids
     * @return Collection<int, Membership> noch bestätigt und vergleichbar
     */
    public function chosen(string $organizationId, array $ids): Collection
    {
        return Membership::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->where('status', Membership::CONFIRMED)->with('account')->orderBy('id')->get()
            ->filter(self::comparable(...))->values()->toBase();
    }

    /**
     * @param  Collection<int, Membership>  $chosen
     * @return array{removal: MembershipRemoval, removed: list<Membership>, kept: int}
     */
    private function apply(MembershipRemoval $removal, Collection $chosen, Account $by): array
    {
        $removed = [];
        foreach ($chosen as $membership) {
            if ($this->memberships->lastAuthorityOf($membership) !== null) {
                continue;   // E48: Die letzte Admin-Person und die letzte genehmigende Stelle bleiben
            }
            $this->memberships->revoke($membership, $by);
            $removed[] = $membership;
        }
        $removal->update(['state' => MembershipRemoval::DONE, 'people' => count($removed), 'membership_ids' => [], 'decided_by' => $by->id, 'decided_at' => Carbon::now()]);

        return ['removal' => $removal, 'removed' => $removed, 'kept' => $chosen->count() - count($removed)];
    }

    private function open(MembershipRemoval $removal): MembershipRemoval
    {
        return MembershipRemoval::query()->whereKey($removal->id)->where('state', MembershipRemoval::REQUESTED)->lockForUpdate()->first()
            ?? throw new ProblemException(409, 'removal_closed', 'Dieser Antrag ist nicht mehr offen.');
    }
}
