<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Instances\ClientPermits;
use App\Models\ClientPermit;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;

/**
 * Vermerke des Betriebs je Anwendung (#170, KONZEPT-ANMELDUNG OA4, FA8, VK13), auf schriftlichen Auftrag:
 *
 *     php artisan ident:client allow <Client-ID> login_only|link_email --order=<Referenz>
 *     php artisan ident:client withdraw <Client-ID> <Vermerk> --order=<Referenz>
 *     php artisan ident:client list
 */
final class ManageClientPermits extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:client {action : allow, withdraw, list}
        {client? : Client-ID der Anwendung in Zitadel} {kind? : login_only oder link_email}
        {--order= : Referenz des Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Vermerke je Anwendung: nur Anmeldung, Adresse beim Verknüpfen';

    public function handle(ClientPermits $permits): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            $this->table(['Anwendung', 'Vermerk', 'Seit', 'Auftrag'], ClientPermit::query()->orderBy('client_id')->orderBy('kind')->get()
                ->map(fn (ClientPermit $p) => [$p->client_id, $p->kind, $p->created_at?->format('Y-m-d') ?? '–', $p->order_reference])->all());

            return self::SUCCESS;
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        [$client, $kind, $order] = [(string) $this->argument('client'), (string) $this->argument('kind'), (string) $this->option('order')];
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt oder ist ungültig: Referenz (1–100 Zeichen, keine Namen).');
        }
        try {
            $changed = match ($action) {
                'allow' => $permits->set($client, $kind, $order, (string) $this->operatorId)->wasRecentlyCreated,
                'withdraw' => $permits->remove($client, $kind),
                default => null,
            };
        } catch (ProblemException $e) {
            return $this->reject($e->getMessage());
        }
        if ($changed === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        if ($changed) {
            $this->audit($action === 'allow' ? 'client_permit.allowed' : 'client_permit.withdrawn', null, ['client_id' => $client, 'kind' => $kind, 'order' => $order]);
        }
        $this->info($changed ? 'Vermerk geändert; er gilt ab dem nächsten Token.' : 'Nichts zu ändern.');

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
