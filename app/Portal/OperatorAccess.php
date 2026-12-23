<?php

namespace App\Portal;

use App\Access\FirstAdmin;
use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\PortalOperator;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Zugang zum Betreiberbereich vergeben (#188): Eine Betreiberperson beantragt, eine zweite genehmigt, nie für das eigene
 * Konto. Entziehen kann jede allein, weil es nur Rechte nimmt. Einträge des Servers ändert nur der Server.
 */
final class OperatorAccess
{
    /** So lange lässt sich ein Antrag genehmigen. */
    public const REQUEST_DAYS = 14;

    public const REVOKED_DAYS = 30;

    public function request(Account $account, string $code, string $order, Account $by, string $operator): PortalOperator
    {
        if ($account->id === $by->id) {
            $this->refuse('Für das eigene Konto kann niemand einen Zugang beantragen.');
        }
        if (count(PortalOperators::able()) < 2) {
            $this->refuse('Es gibt noch keine zweite Betreiberperson, die genehmigen könnte. Die ersten zwei trägt der Betrieb auf dem Server ein.');
        }
        $this->assertAccount($account);
        if (! PortalOperators::usable($code)) {
            $this->refuse('Dieses Kürzel geht nicht: 2 bis 40 Zeichen aus Buchstaben, Ziffern, Punkt, Binde- und Unterstrich, und noch nicht vergeben.');
        }

        return DB::transaction(function () use ($account, $code, $order, $by, $operator): PortalOperator {
            self::expire($operator);   // gibt Konto und Kürzel frei
            if (PortalOperator::query()->where('account_id', $account->id)->whereIn('state', [PortalOperator::REQUESTED, PortalOperator::ACTIVE])->exists()) {
                $this->refuse('Dieses Konto hat den Zugang schon, oder ein Antrag ist offen.');
            }
            // Ein Kürzel steht im Protokoll für eine Person, auch nach dem Ende ihres Zugangs
            $taken = PortalOperator::query()->whereRaw('lower(code) = ?', [strtolower($code)])
                ->where(fn ($q) => $q->whereIn('state', [PortalOperator::REQUESTED, PortalOperator::ACTIVE])->orWhere(fn ($q) => $q->where('state', PortalOperator::REVOKED)->where('account_id', '!=', $account->id)))->exists();
            if ($taken) {
                $this->refuse('Dieses Kürzel gehört oder gehörte einer anderen Person. Bitte ein anderes wählen.');
            }

            return PortalOperator::query()->create(['account_id' => $account->id, 'code' => $code, 'state' => PortalOperator::REQUESTED, 'requested_by' => $by->id, 'requested_operator' => $operator, 'order_reference' => $order]);
        });
    }

    public function approve(PortalOperator $entry, Account $by, string $operator): PortalOperator
    {
        return $this->change($entry, PortalOperator::REQUESTED, function (PortalOperator $current) use ($by, $operator): array {
            if (in_array($by->id, [$current->requested_by, $current->account_id], true) || OperatorLog::same($operator, $current->requested_operator)) {
                $this->refuse('Genehmigen muss eine zweite Betreiberperson: nicht die beantragende und nicht die vorgesehene.');
            }
            if ($current->created_at < self::limit()) {
                $this->refuse('Der Antrag ist älter als '.self::REQUEST_DAYS.' Tage. Bitte neu beantragen.');
            }
            if ($current->requested_by === null || ! isset(PortalOperators::all()[strtolower($current->requested_by)])) {
                $this->refuse('Die beantragende Person gehört nicht mehr zum Betrieb. Bitte neu beantragen.');
            }
            $this->assertAccount($current->account);
            if (! PortalOperators::usable($current->code)) {
                $this->refuse('Das Kürzel ist inzwischen vergeben. Bitte neu beantragen.');
            }

            return ['state' => PortalOperator::ACTIVE, 'approved_by' => $by->id, 'approved_operator' => $operator, 'decided_at' => Carbon::now()];
        });
    }

    public function reject(PortalOperator $entry): PortalOperator
    {
        return $this->change($entry, PortalOperator::REQUESTED, fn (): array => ['state' => PortalOperator::REJECTED, 'decided_at' => Carbon::now(), 'ended_at' => Carbon::now()]);
    }

    public function revoke(PortalOperator $entry): PortalOperator
    {
        return $this->change($entry, PortalOperator::ACTIVE, fn (): array => ['state' => PortalOperator::REVOKED, 'ended_at' => Carbon::now()]);
    }

    /** Verfallene Anträge beenden, mit Eintrag im Protokoll (täglich und vor jedem neuen Antrag). */
    public static function expire(string $operator): int
    {
        return DB::transaction(function () use ($operator): int {
            $old = PortalOperator::query()->where('state', PortalOperator::REQUESTED)->where('created_at', '<', self::limit())->orderBy('id')->lockForUpdate()->get();
            foreach ($old as $entry) {
                $entry->update(['state' => PortalOperator::REJECTED, 'ended_at' => Carbon::now()]);
                OperatorLog::record($operator, 'operator_access.expired', null, ['entry_id' => $entry->id, 'account_id' => $entry->account_id, 'operator_code' => $entry->code]);
            }

            return $old->count();
        });
    }

    /** Wurde vor Kurzem jemandem der Zugang entzogen? Dann zählt die Person bei Link und Code noch mit ({@see FirstAdmin::codeByOther}). */
    public static function revokedLately(): int
    {
        return PortalOperator::query()->where('state', PortalOperator::REVOKED)->where('ended_at', '>=', Carbon::now()->subDays(self::REVOKED_DAYS))->distinct()->count('account_id');
    }

    /** Beendete Einträge nach derselben Frist wie Zuweisungen löschen. */
    public static function purge(): int
    {
        return (int) PortalOperator::query()->where('ended_at', '<', Carbon::now()->subYears(max(1, (int) config('ident.assignments.retention_years', 5))))->delete();
    }

    public static function limit(): Carbon
    {
        return Carbon::now()->subDays(self::REQUEST_DAYS);
    }

    /** @param  callable(PortalOperator): array<string, mixed>  $step */
    private function change(PortalOperator $entry, string $state, callable $step): PortalOperator
    {
        return DB::transaction(function () use ($entry, $state, $step): PortalOperator {
            $current = PortalOperator::query()->whereKey($entry->id)->where('state', $state)->lockForUpdate()->first() ?? $this->refuse('Dieser Eintrag ist nicht mehr offen.');
            $current->update($step($current));

            return $current;
        });
    }

    private function assertAccount(Account $account): void
    {
        if ($account->subject === null) {
            $this->refuse('Mit diesem Konto hat sich noch niemand angemeldet. Zuerst einmal anmelden, dann beantragen.');
        }
        if (PortalRights::locked($account)) {
            $this->refuse('Dieses Konto ist gesperrt.');
        }
        if (in_array(strtolower((string) $account->id), PortalOperators::named()[0], true)) {
            $this->refuse('Dieses Konto steht schon auf dem Server.');
        }
    }

    private function refuse(string $detail): never
    {
        throw new ProblemException(422, 'invalid_operator_access', $detail);
    }
}
