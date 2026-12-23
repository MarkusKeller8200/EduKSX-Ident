<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Instances\LoginServiceClients;
use App\Instances\UnlistedClients;
use App\Models\Account;
use App\Models\LoginServiceClient;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Anwendungen des Anmeldedienstes selbst und Anfragen ohne Eintrag (#174, KONZEPT-ANMELDUNG §4b OA10):
 *
 *     php artisan ident:login-client request <Client-ID> --label=<Bezeichnung> --purpose=<Zweck> --by=<Konto> --order=<Referenz>
 *     php artisan ident:login-client remove <Client-ID> --by=<Konto> --order=<Referenz>          (Antrag)
 *     php artisan ident:login-client confirm <Client-ID> --by=<anderes Konto> --order=<Referenz> (Aufnahme oder Entfernen)
 *     php artisan ident:login-client reject <Client-ID> --order=<Referenz>
 *     php artisan ident:login-client list       (Liste, auch für die Überprüfung nach PP15)
 *     php artisan ident:login-client unlisted   (Anwendungen ohne Eintrag, je Tag)
 *     php artisan ident:login-client maintain   (täglich)
 */
final class ManageLoginClients extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:login-client {action : request, remove, confirm, reject, list, unlisted, maintain}
        {client? : Client-ID der Anwendung in Zitadel} {--label= : Bezeichnung} {--purpose= : Zweck}
        {--by= : Handelndes Konto} {--order= : Referenz des Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Anwendungen des Anmeldedienstes führen, Anwendungen ohne Eintrag zeigen';

    public function handle(LoginServiceClients $clients): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            return $this->list();
        }
        if ($action === 'unlisted') {
            return $this->unlisted();
        }
        if ($action === 'maintain') {
            return $this->maintain($clients);
        }
        if ($this->operator() === null) {
            return self::INVALID;
        }
        [$client, $order, $operator] = [(string) $this->argument('client'), (string) $this->option('order'), (string) $this->operatorId];
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt oder ist ungültig: Referenz (1–100 Zeichen, keine Namen).');
        }
        $id = $this->option('by');
        $by = is_string($id) && Str::isUuid($id) ? Account::query()->find($id) : null;
        // nie freien Text ins Protokoll: Mit Punkt könnte es eine E-Mail-Adresse sein
        $details = ['client_id' => preg_match(LoginServiceClients::CLIENT, $client) === 1 && ! str_contains($client, '.') ? $client : null, 'by' => $by?->id, 'order' => $order];
        try {
            $event = match ($action) {
                'request' => $this->requested($clients, $client, $this->acting($by), $order, $operator),
                'remove' => $this->removal($clients, $client, $this->acting($by), $operator),
                'confirm' => $clients->confirm($client, $this->acting($by), $order, $operator) ? 'added' : 'removed',
                'reject' => $this->rejected($clients, $client),
                default => null,
            };
        } catch (ProblemException $e) {
            $this->audit("login_client.{$action}", null, [...$details, 'result' => 'denied']);

            return $this->reject($e->getMessage());
        }
        if ($event === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        $this->audit("login_client.{$event}", null, $details);
        $this->info(match ($event) {
            'requested' => 'Beantragt; der Eintrag gilt erst, wenn eine zweite Person ihn bestätigt (confirm, anderes Konto und anderes Kürzel).',
            'removal_requested' => 'Entfernen beantragt; der Eintrag gilt weiter, bis eine zweite Person bestätigt (confirm).',
            'added' => 'Aufgenommen; gilt ab dem nächsten Token.',
            'removed' => 'Entfernt; gilt ab dem nächsten Token.',
            default => 'Antrag geschlossen.',
        });

        return self::SUCCESS;
    }

    private function requested(LoginServiceClients $clients, string $client, Account $by, string $order, string $operator): string
    {
        $clients->request($client, (string) $this->option('label'), (string) $this->option('purpose'), $by, $order, $operator);

        return 'requested';
    }

    private function removal(LoginServiceClients $clients, string $client, Account $by, string $operator): string
    {
        $clients->requestRemoval($client, $by, $operator);

        return 'removal_requested';
    }

    private function rejected(LoginServiceClients $clients, string $client): string
    {
        $clients->reject($client);

        return 'rejected';
    }

    private function acting(?Account $by): Account
    {
        return $by ?? throw new ProblemException(422, 'invalid_login_client', 'Konto nicht gefunden: --by=<ID>.');
    }

    private function list(): int
    {
        $states = [LoginServiceClient::REQUESTED => 'wartet auf die zweite Person', LoginServiceClient::ACTIVE => 'gilt', LoginServiceClient::REMOVAL => 'gilt, Entfernen beantragt'];
        $this->table(['Anwendung', 'Bezeichnung', 'Zweck', 'Zustand', 'Seit', 'Auftrag'], LoginServiceClient::query()->orderBy('label')->get()
            ->map(fn (LoginServiceClient $c) => [$c->client_id, $c->label, $c->purpose, $states[$c->state] ?? $c->state, $c->created_at?->format('Y-m-d') ?? '–', $c->order_reference])->all());

        return self::SUCCESS;
    }

    private function unlisted(): int
    {
        $this->line('Höchstens die 500 neusten Zeilen.');
        $this->line(UnlistedClients::refuses() ? 'Anwendungen ohne Eintrag werden abgewiesen.' : 'Anwendungen ohne Eintrag werden nur gemeldet, noch nicht abgewiesen (nur für test).');
        $this->table(['Tag (UTC)', 'Anwendung', 'Anfragen'], DB::table('unlisted_client_requests')->orderByDesc('day')->orderBy('client_id')->limit(500)->get()
            ->map(fn (object $r) => [substr((string) $r->day, 0, 10), $r->client_id, $r->requests])->all());

        return self::SUCCESS;
    }

    private function maintain(LoginServiceClients $clients): int
    {
        $expired = $clients->expire();
        $deleted = UnlistedClients::prune();
        $seen = DB::table('unlisted_client_requests')->where('day', Carbon::yesterday()->toDateString())->count();
        if ($seen > 0) {
            Log::warning('ident.clients.unlisted', ['clients' => $seen, 'refused' => UnlistedClients::refuses()]);
        }
        if (($both = $clients->listedModules()) > 0) {
            Log::error('ident.clients.listed_module', ['clients' => $both]);
        }
        $this->info("Anwendungen ohne Eintrag gestern: {$seen}; {$expired} Anträge verfallen, {$deleted} Zahlen gelöscht.");

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
