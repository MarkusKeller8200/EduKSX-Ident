<?php

namespace App\Accounts;

use App\Models\Account;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Konto zum Aufruf aus Zitadel finden, verknüpfen oder anlegen (#62, B5). Zwei Instanzen der Brücke teilen sich die
 * Datenbank und können denselben ersten Aufruf gleichzeitig erhalten. Deshalb entscheiden die eindeutigen Schlüssel
 * (`issuer` + `subject`, `edulog_tech_id`), nicht eine vorherige Suche:
 *
 * - Anlegen mit `createOrFirst`: Wer zu spät kommt, liest das Konto des anderen Aufrufs.
 * - Verknüpfen eines Edulog-Kontos mit einem bedingten UPDATE: nur, wenn `subject` noch leer oder schon dasselbe ist.
 *   Ein gesetztes, anderes `subject` wird nie überschrieben; der Aufruf wird abgewiesen und es entsteht keine
 *   Dublette (Auflage Datenschutz zu #62). Die Administration klärt den Fall.
 *
 * Protokolliert werden nur ein fester Ereignisname und die Konto-UUID, nie Name, E-Mail, `subject` oder Meldungstexte
 * der Datenbank (sie enthalten die Werte).
 */
final class AccountLinker
{
    public function forZitadelUser(string $issuer, string $subject, ?string $techId, ?string $name, ?string $email): Account
    {
        if ($subject === '') {
            throw new ProblemException(400, 'missing_subject', 'Der Aufruf enthält keine Kennung der Person.');
        }

        $account = $this->find($issuer, $subject);
        if ($account !== null) {
            return $account;
        }

        if ($techId !== null && $techId !== '') {
            $edulog = Account::query()->where('edulog_tech_id', $techId)->first();
            if ($edulog !== null) {
                return $this->link($edulog, $issuer, $subject);
            }
        }

        return Account::query()->createOrFirst(['issuer' => $issuer, 'subject' => $subject],
            ['display_name' => $name, 'email' => $email]);
    }

    private function link(Account $account, string $issuer, string $subject): Account
    {
        try {
            // Savepoint bzw. Transaktion: scheitert das UPDATE am Schlüssel issuer + subject, bleibt die Verbindung nutzbar
            $linked = DB::transaction(fn () => Account::query()->whereKey($account->id)
                ->where(fn ($q) => $q->whereNull('subject')
                    ->orWhere(fn ($q) => $q->where('subject', $subject)->where('issuer', $issuer)))
                ->update(['subject' => $subject, 'issuer' => $issuer, 'lock_version' => DB::raw('lock_version + 1')]));
        } catch (UniqueConstraintViolationException) {
            // Ein gleichzeitiger Aufruf ohne Edulog-Kennung hat das Konto zu dieser Kennung schon angelegt
            $linked = 0;
        }

        if ($linked === 1) {
            return $account->refresh();
        }
        // Nach dem abgefangenen Schlüsselfehler: Ist das Konto zur Kennung doch das Edulog-Konto, ist alles in Ordnung
        $existing = $this->find($issuer, $subject);
        if ($existing !== null && $existing->id === $account->id) {
            return $existing;
        }

        Log::warning('ident.account_link_conflict', ['account' => $account->id]);

        throw new ProblemException(409, 'account_link_conflict',
            'Das Edulog-Konto ist bereits mit einem anderen Konto verknüpft. Bitte die Administration kontaktieren.');
    }

    private function find(string $issuer, string $subject): ?Account
    {
        return Account::query()->where('issuer', $issuer)->where('subject', $subject)->first();
    }
}
