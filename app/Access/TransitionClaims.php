<?php

namespace App\Access;

use App\Models\Account;
use App\Models\Transition;
use App\Models\TransitionClaim;
use App\Models\TransitionTransfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Einlösecodes im Übertritt (#37; KONZEPT-IDENT §3d UT14, UT16, IA13 a). Die Registry hinterlegt Kennung, Hashwert und
 * Fristende; die Person löst den Code mit ihrem eigenen Konto ein. Ein Code gibt nie ein Recht. Jeder Schritt sperrt zuerst
 * den Übertritt: So sehen sich Hinterlegen, Einlösen, Bestätigen und Abschliessen.
 */
final class TransitionClaims
{
    /** Höchstens so viele hinterlegte Codes je Übertritt (IA13). */
    public const MAX = 1000;

    /** Ein Code gilt höchstens so viele Tage (UT6). */
    public const DAYS = 14;

    /**
     * Codes hinterlegen: alle oder keiner. Gleiche Kennung mit gleichem Inhalt ändert nichts.
     *
     * @param  list<array{claim_id: string, claim_hash: string, expires_at: Carbon}>  $claims  geprüft nach `spec/v2/transition-claims-request`
     * @return 'ok'|'not_found'|'conflict'|'too_many'
     */
    public function deposit(string $transitionId, string $organizationId, array $claims): string
    {
        return DB::transaction(function () use ($transitionId, $organizationId, $claims): string {
            if (self::lock($transitionId, $organizationId) === null) {
                return 'not_found';
            }
            $this->expire($transitionId);
            $known = TransitionClaim::query()->where('transition_id', $transitionId)->whereIn('claim_id', array_column($claims, 'claim_id'))->get()->keyBy('claim_id');
            $new = [];
            foreach ($claims as $claim) {
                $current = $known[$claim['claim_id']] ?? null;
                if ($current === null) {
                    $new[] = $claim;
                } elseif ($current->claim_hash === null || ! hash_equals($current->claim_hash, $claim['claim_hash']) || $current->expires_at?->getTimestamp() !== $claim['expires_at']->getTimestamp()) {
                    return 'conflict';
                }
            }
            // derselbe Hashwert unter einer anderen Kennung wäre derselbe Code
            if ($new !== [] && TransitionClaim::query()->whereIn('claim_hash', array_column($new, 'claim_hash'))->exists()) {
                return 'conflict';
            }
            if ($this->live($transitionId)->count() + count($new) > self::MAX) {
                return 'too_many';
            }
            foreach ($new as $claim) {
                TransitionClaim::query()->create(['transition_id' => $transitionId, 'state' => TransitionClaim::OPEN, ...$claim]);
            }

            return 'ok';
        }, 3);
    }

    /**
     * Hinterlegte Codes, je nur offen oder eingelöst. Gehört ein eingelöster zu einem gelöschten Konto, fehlt er.
     *
     * @return list<array{claim_id: string, state: string}>
     */
    public function states(string $transitionId): array
    {
        return array_values($this->live($transitionId)->orderBy('claim_id')->get()
            ->map(fn (TransitionClaim $c): array => ['claim_id' => $c->claim_id, 'state' => $c->state])->all());
    }

    /** Code löschen, mit ihm eine offene Übergabe, die ihn nennt; eine bestätigte Zuweisung bleibt (UT16). */
    public function delete(string $transitionId, string $organizationId, string $claimId): bool
    {
        return DB::transaction(function () use ($transitionId, $organizationId, $claimId): bool {
            if (self::lock($transitionId, $organizationId) === null) {
                return false;
            }
            $claim = $this->live($transitionId)->where('claim_id', $claimId)->lockForUpdate()->first();
            if ($claim === null) {
                return false;
            }
            $this->end($claim);

            return true;
        }, 3);
    }

    /**
     * Einlösen mit dem eigenen Konto. Unbekannt, verfallen und verbraucht sehen gleich aus (null).
     */
    public function redeem(Account $account, #[\SensitiveParameter] string $code): ?TransitionClaim
    {
        if (preg_match('/^[A-Za-z0-9_-]{43,200}$/D', $code) !== 1) {
            return null;
        }
        $hash = hash('sha256', $code);

        return DB::transaction(function () use ($account, $hash): ?TransitionClaim {
            $transitionId = TransitionClaim::query()->where('claim_hash', $hash)->value('transition_id');
            if (! is_string($transitionId) || self::lock($transitionId) === null) {
                return null;
            }
            $claim = $this->live($transitionId)->where('claim_hash', $hash)->where('state', TransitionClaim::OPEN)->lockForUpdate()->first();
            $claim?->forceFill(['state' => TransitionClaim::REDEEMED, 'account_id' => $account->id])->save();

            return $claim;
        }, 3);
    }

    /** Eigenen eingelösten Vorschlag zurückziehen (UT14). */
    public function withdraw(Account $account, string $id): ?TransitionClaim
    {
        return DB::transaction(function () use ($account, $id): ?TransitionClaim {
            $transitionId = TransitionClaim::query()->whereKey($id)->where('account_id', $account->id)->value('transition_id');
            if (! is_string($transitionId) || self::lock($transitionId) === null) {
                return null;
            }
            $claim = $this->live($transitionId)->whereKey($id)->where('account_id', $account->id)->lockForUpdate()->first();
            if ($claim !== null) {
                $this->end($claim);
            }

            return $claim;
        }, 3);
    }

    /**
     * Eigene eingelöste Vorschläge, die noch auf die Schule warten.
     *
     * @return list<TransitionClaim>
     */
    public function waiting(Account $account): array
    {
        return array_values(TransitionClaim::query()->where('account_id', $account->id)->where('state', TransitionClaim::REDEEMED)->where('expires_at', '>', Carbon::now())
            ->whereHas('transition', fn (Builder $q) => $q->where('state', Transition::OPEN))->with('transition.organization')->orderBy('expires_at')->orderBy('id')->get()->all());
    }

    /** Abschluss: offene Codes und Bindungen ohne Zuweisung enden sofort, dazu jede Übergabe (UT14). Innerhalb der Transaktion der Meldung. */
    public static function close(Transition $transition): void
    {
        TransitionTransfer::query()->where('transition_id', $transition->id)->delete();
        self::spendAll(TransitionClaim::query()->where('transition_id', $transition->id)->where('state', '!=', TransitionClaim::SPENT));
    }

    /** Verfallene Codes und Übergaben löschen, dazu Bindungen gelöschter Konten; jede Minute. */
    public function prune(): int
    {
        $count = (int) TransitionTransfer::query()->where('expires_at', '<=', Carbon::now())->delete();

        return $count + self::spendAll(TransitionClaim::query()->where(fn (Builder $q) => $q->where('expires_at', '<=', Carbon::now())
            ->orWhere(fn (Builder $o) => $o->where('state', TransitionClaim::REDEEMED)->whereNull('account_id'))));
    }

    /**
     * Offenen Übertritt sperren; null, wenn es ihn für diese Organisation nicht gibt oder er abgeschlossen ist.
     */
    public static function lock(string $transitionId, ?string $organizationId = null): ?Transition
    {
        return Transition::query()->whereKey($transitionId)->when($organizationId !== null, fn (Builder $q) => $q->where('organization_id', $organizationId))
            ->where('state', Transition::OPEN)->lockForUpdate()->first();
    }

    /** @return Builder<TransitionClaim> hinterlegt, nicht verfallen, bei eingelösten mit bestehendem Konto */
    private function live(string $transitionId): Builder
    {
        return TransitionClaim::query()->where('transition_id', $transitionId)->where('state', '!=', TransitionClaim::SPENT)->where('expires_at', '>', Carbon::now())
            ->where(fn (Builder $q) => $q->where('state', TransitionClaim::OPEN)->orWhereNotNull('account_id'));
    }

    private function end(TransitionClaim $claim): void
    {
        foreach (TransitionTransfer::query()->where('transition_id', $claim->transition_id)->get() as $transfer) {
            if (in_array($claim->claim_id, array_column($transfer->entries, 'claim_id'), true)) {
                $transfer->delete();
            }
        }
        $claim->spend();
    }

    private function expire(string $transitionId): void
    {
        self::spendAll(TransitionClaim::query()->where('transition_id', $transitionId)->where('expires_at', '<=', Carbon::now()));
    }

    /** @param  Builder<TransitionClaim>  $query */
    private static function spendAll(Builder $query): int
    {
        return (int) $query->update(['state' => TransitionClaim::SPENT, 'claim_hash' => null, 'account_id' => null, 'expires_at' => null]);
    }
}
