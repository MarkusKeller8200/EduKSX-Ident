<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Instances\ClientPermits;
use App\Models\Account;
use App\Models\ClientPermit;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Vermerke des Betriebs je Anwendung (#170, KONZEPT-ANMELDUNG OA4, FA8, VK13), auf schriftlichen Auftrag:
 *
 *     php artisan ident:client allow <Client-ID> login_only --order=<Referenz>
 *     php artisan ident:client allow <Client-ID> link_email --by=<Konto> --order=<Referenz> [--school-consent]   (Antrag)
 *     php artisan ident:client confirm <Client-ID> link_email --by=<anderes Konto> --order=<Referenz>
 *     php artisan ident:client withdraw <Client-ID> login_only --order=<Referenz>
 *     php artisan ident:client withdraw <Client-ID> link_email --reason=<Grund> --order=<Referenz>   (eine Person genügt)
 *     php artisan ident:client list
 */
final class ManageClientPermits extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:client {action : allow, confirm, withdraw, list}
        {client? : Client-ID der Anwendung in Zitadel} {kind? : login_only oder link_email}
        {--by= : Handelndes Konto (link_email)} {--school-consent : Die Schule hat zugestimmt (link_email bei fester Organisation)}
        {--reason= : Grund beim Entfernen von link_email (feature_off, order, school, incident, mistake)}
        {--order= : Referenz des Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    /** Gründe beim Entfernen: feste Werte statt Text, damit keine Angaben zu Personen ins Protokoll gelangen (FA8). */
    private const REASONS = ['feature_off', 'order', 'school', 'incident', 'mistake'];

    protected $description = 'Vermerke je Anwendung: nur Anmeldung, Adresse beim Verknüpfen';

    public function handle(ClientPermits $permits): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            $this->table(['Anwendung', 'Vermerk', 'Zustand', 'Zustimmung der Schule', 'Seit', 'Auftrag'], ClientPermit::query()->orderBy('client_id')->orderBy('kind')->get()
                ->map(fn (ClientPermit $p) => [$p->client_id, $p->kind, $p->state === ClientPermit::ACTIVE ? 'gilt' : 'wartet auf die zweite Person', $p->school_consent ? 'ja' : '–', $p->created_at?->format('Y-m-d') ?? '–', $p->order_reference])->all());

            return self::SUCCESS;
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        [$client, $kind, $order] = [(string) $this->argument('client'), (string) $this->argument('kind'), (string) $this->option('order')];
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt oder ist ungültig: Referenz (1–100 Zeichen, keine Namen).');
        }
        $id = $this->option('by');
        $by = is_string($id) && Str::isUuid($id) ? Account::query()->find($id) : null;
        $details = ['client_id' => $client, 'kind' => $kind, 'by' => $by?->id, 'order' => $order];
        if ($action === 'withdraw' && $kind === ClientPermit::LINK_EMAIL) {
            $reason = $this->option('reason');
            if (! in_array($reason, self::REASONS, true)) {
                return $this->reject('--reason fehlt oder ist ungültig: '.implode(', ', self::REASONS).'.');
            }
            $details['reason'] = $reason;
            $active = ClientPermits::has($client, $kind);
        }
        try {
            $changed = match ($action) {
                'allow' => $permits->set($client, $kind, $order, (string) $this->operatorId, $by, (bool) $this->option('school-consent'))->wasRecentlyCreated,
                'confirm' => $this->confirmed($permits, $client, $kind, $by, $details),
                'withdraw' => $permits->remove($client, $kind),
                default => null,
            };
        } catch (ProblemException $e) {
            if ($action !== 'withdraw' && $kind === ClientPermit::LINK_EMAIL) {
                $this->audit('client_permit.'.($action === 'confirm' ? 'allowed' : 'requested'), null, [...$details, 'result' => 'denied']);
            }

            return $this->reject($e->getMessage());
        }
        if ($changed === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        if ($changed) {
            $request = $action === 'allow' && $kind === ClientPermit::LINK_EMAIL;
            $this->audit('client_permit.'.($request ? 'requested' : ($action === 'withdraw' ? 'withdrawn' : 'allowed')), null,
                [...$details, ...($request ? ['school_consent' => (bool) $this->option('school-consent')] : [])]);
        }
        $this->info(match (true) {
            ! $changed => 'Nichts zu ändern.',
            $action === 'allow' && $kind === ClientPermit::LINK_EMAIL => 'Beantragt; der Vermerk gilt erst, wenn eine zweite Person ihn bestätigt (confirm, anderes Konto und anderes Kürzel).',
            $active ?? false => 'Entfernt; gilt ab dem nächsten Token. Bitte jetzt der Stelle melden, die das Modul verantwortet: Sie schaltet die Anzeige beim Verknüpfen aus (BETRIEB §9b).',
            default => 'Vermerk geändert; er gilt ab dem nächsten Token.',
        });

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $details  um den Antrag ergänzt: Das Protokoll nennt beide Personen (FA8) */
    private function confirmed(ClientPermits $permits, string $client, string $kind, ?Account $by, array &$details): bool
    {
        if ($by === null) {
            throw new ProblemException(422, 'invalid_client_permit', 'Konto nicht gefunden: --by=<ID>.');
        }
        $details += $permits->confirm($client, $kind, $by, (string) $this->operatorId);

        return true;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
