<?php

namespace App\Membership;

use App\Access\AccessNotices;
use App\Access\AssignmentReview;
use App\Access\ModuleRoleUpkeep;
use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Portal\PortalMail;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Befristete Zugehörigkeiten (#260, KONZEPT-IDENT ZK9): Ident erfährt nicht, wenn jemand mit einem Schulkonto die Schule verlässt.
 * Zugehörigkeiten aus Einladungen enden darum mit dem Schuljahr, ausser die Schule bestätigt sie in der Überprüfung (ab 1. Juni).
 * Zugehörigkeiten aus Edulog sind nicht befristet: Dort meldet der Anbieter den Stand.
 */
final class MembershipTerms
{
    /** War jemand nur als letzte Admin-Person geblieben (E48) und gibt es nun eine andere, bleibt so viel Zeit für die Bestätigung. */
    public const GRACE_DAYS = 30;

    public function __construct(private readonly Memberships $memberships, private readonly AccessNotices $notices) {}

    /** Ende des Schuljahres, exklusiv. Ab dem 1. Juni zählt eine Bestätigung schon für das nächste, wie bei den Rollen (E28). */
    public static function end(): Carbon
    {
        return Carbon::instance(AssignmentReview::cycle()->start->modify('+1 year'))->utc();
    }

    public static function limited(Membership $membership): bool
    {
        return $membership->source === 'invitation' && $membership->account !== null && $membership->account->edulog_tech_id === null;
    }

    /** @return Builder<Membership> bestätigte, befristete Zugehörigkeiten */
    private static function query(?string $organizationId = null): Builder
    {
        return Membership::query()->where('status', Membership::CONFIRMED)->where('source', 'invitation')->whereHas('account', fn (Builder $q) => $q->whereNull('edulog_tech_id'))
            ->when($organizationId !== null, fn (Builder $q) => $q->where('organization_id', $organizationId));
    }

    /** @return Builder<Membership> was in diesem Durchgang noch zu bestätigen ist; ausserhalb davon nichts */
    public static function due(string $organizationId): Builder
    {
        return self::query($organizationId)->whereNotNull('valid_until')->where('valid_until', '<', self::end());
    }

    /** Anzahl offener Bestätigungen je Organisation, für den Meldeauftrag zur Überprüfung (E28).
     *
     * @return array<string, int>
     */
    public static function dueCounts(): array
    {
        return self::query()->whereNotNull('valid_until')->where('valid_until', '<', self::end())->selectRaw('organization_id, count(*) as n')->groupBy('organization_id')
            ->pluck('n', 'organization_id')->mapWithKeys(fn (mixed $n, string $id): array => [strtolower($id) => (int) $n])->all();
    }

    /** In der Überprüfung bestätigen: gilt danach bis zum Ende des nächsten Schuljahres. */
    public function extend(Membership $membership, Account $by): Membership
    {
        return DB::transaction(function () use ($membership, $by): Membership {
            $this->memberships->assertAdminOf($membership, $by);
            $current = self::query((string) $membership->organization_id)->whereKey($membership->id)->lockForUpdate()->first();
            if ($current === null || $current->valid_until === null || $current->valid_until >= self::end()) {
                throw new ProblemException(409, 'membership_not_due', 'Diese Zugehörigkeit ist jetzt nicht zu bestätigen. Verlängern geht nur in der Überprüfung ab dem 1. Juni.');
            }
            $this->memberships->setEnd($current, self::end(), $by);

            return $current;
        });
    }

    /**
     * Alle fünf Minuten: Ende setzen, wo es fehlt (Zugehörigkeiten von vor dieser Version), und Abgelaufenes beenden. Die letzte
     * Admin-Person und die letzte genehmigende Stelle bleiben und werden einmal gemeldet (E48).
     *
     * @return array{limited: int, ended: int, kept: int}
     */
    public function run(string $operator): array
    {
        $result = ['limited' => 0, 'ended' => 0, 'kept' => 0];
        foreach (self::query()->whereNull('valid_until')->lazyById(200) as $membership) {
            $this->memberships->setEnd($membership, self::end(), null);
            $result['limited']++;
        }
        foreach (self::query()->where('valid_until', '<=', Carbon::now())->orderBy('id')->pluck('id') as $id) {
            try {
                $ended = DB::transaction(fn (): Membership|bool => $this->finish((string) $id, $operator), 3);
            } catch (Throwable $e) {
                report($e);   // eine Zugehörigkeit hält die übrigen Schulen nicht auf; der nächste Lauf versucht es wieder

                continue;
            }
            if ($ended instanceof Membership) {
                $result['ended']++;
                if ($ended->organization !== null) {
                    PortalMail::membership($ended->organization, $ended->account, PortalMail::REVOKED);
                }
            } elseif ($ended) {
                $result['kept']++;
            }
        }

        return $result;
    }

    /** @return Membership|bool beendet; true = bleibt und neu gemeldet, false = nichts zu tun */
    private function finish(string $id, string $operator): Membership|bool
    {
        $organizationId = Membership::query()->whereKey($id)->value('organization_id');
        if ($organizationId === null) {
            return false;
        }
        Organization::query()->whereKey($organizationId)->lockForUpdate()->first();   // gleiche Sperre wie beim Entzug über die Liste
        app(ModuleRoleUpkeep::class)->holdSchool((string) $organizationId);
        // alle abgelaufenen dieser Schule sperren: Zwei Admin-Personen, die gleichzeitig ablaufen, kommen nacheinander dran
        $membership = self::query((string) $organizationId)->where('valid_until', '<=', Carbon::now())->orderBy('id')->lockForUpdate()->get()->first(fn (Membership $m): bool => $m->id === $id);
        if ($membership === null) {
            return false;
        }
        $last = $this->memberships->lastAuthorityOf($membership);
        if ($last !== null) {
            if ($membership->kept_at !== null) {
                return false;
            }
            $membership->forceFill(['kept_at' => Carbon::now()])->save();
            if ($last->review_reported_at === null || $last->review_reported_at < $membership->valid_until) {
                $last->forceFill(['review_reported_at' => Carbon::now()])->save();
                $this->notices->forAssignment($last, 'review_overdue');
            }
            OperatorLog::record($operator, 'membership.expiry_kept', (string) $organizationId, ['membership_id' => $id]);

            return true;
        }
        if ($membership->kept_at !== null) {
            // niemand konnte sie bisher bestätigen: Die neue Admin-Person erhält Zeit dafür
            $this->memberships->setEnd($membership, Carbon::now()->addDays(self::GRACE_DAYS), null);
            OperatorLog::record($operator, 'membership.expiry_deferred', (string) $organizationId, ['membership_id' => $id]);

            return false;
        }
        $this->memberships->revoke($membership, null);
        OperatorLog::record($operator, 'membership.expired', (string) $organizationId, ['membership_id' => $id]);

        return $membership;
    }
}
