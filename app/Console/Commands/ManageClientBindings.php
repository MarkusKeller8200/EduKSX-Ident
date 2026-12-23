<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Instances\ClientBindings;
use App\Models\Account;
use App\Models\ClientBinding;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Anwendung einer Installation fest ihrer Organisation zuordnen (#162, KONZEPT-ANMELDUNG §4b OA2), auf schriftlichen
 * Auftrag und mit zweiter Person. Ident hat dafür keine Oberfläche (E55).
 */
final class ManageClientBindings extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:binding {action : request, approve, reject, end, list, maintain}
        {target? : Name der Instanz (request), sonst ID der Zuordnung}
        {--by= : Konto der handelnden Person (request, approve)}
        {--order= : Referenz des Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Anwendungen der Installationen fest einer Organisation zuordnen';

    public function handle(ClientBindings $bindings): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $action = (string) $this->argument('action');
        $operator = (string) $this->operatorId;
        if ($action === 'maintain') {
            $r = $bindings->maintain($operator);
            if ($r['requests'] > 0) {
                Log::error('ident.client_bindings.open', ['requests' => $r['requests']]);   // Morgenbericht: nur die Anzahl
            }
            $this->info("Zuordnungen: {$r['requests']} Anträge offen, {$r['expired']} verfallen, {$r['deleted']} gelöscht, {$r['reduced']} gekürzt.");

            return self::SUCCESS;
        }
        if ($action === 'list') {
            $this->table(['Zuordnung', 'Anwendung', 'Instanz', 'Modul', 'Organisation', 'Zustand', 'Seit'], ClientBinding::query()->with(['module', 'instance'])
                ->orderBy('client_id')->orderBy('created_at')->get()->map(fn (ClientBinding $b) => [$b->id, $b->client_id, $b->instance->name ?? '–',
                    $b->module->module_key ?? '–', $b->organization_id ?? 'gelöscht', $b->state, ($b->ended_at ?? $b->decided_at ?? $b->created_at)?->format('Y-m-d') ?? '–'])->all());

            return self::SUCCESS;
        }
        $order = (string) $this->option('order');
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt oder ist ungültig: Referenz (1–100 Zeichen, keine Namen).');
        }
        try {
            $result = match ($action) {
                'request' => $bindings->request(ModuleInstance::query()->where('name', (string) $this->argument('target'))->firstOrFail(), $this->account(), $order, $operator),
                'approve' => $bindings->approve($this->binding(), $this->account(), $order, $operator),
                'reject' => $bindings->reject($this->binding(), $order, $operator),
                'end' => $bindings->end($this->binding(), $order, $operator),
                default => null,
            };
        } catch (ProblemException $e) {
            $this->audit("client_binding.{$action}", null, ['binding_id' => $this->id($this->argument('target')), 'by' => $this->id($this->option('by')), 'result' => 'denied', 'order' => $order]);

            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Instanz, Konto oder Zuordnung nicht gefunden.');
        }
        if ($result === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        $this->audit("client_binding.{$action}", $result->organization_id, ['binding_id' => $result->id, 'client_id' => $result->client_id, 'instance_id' => $result->instance_id,
            'module_id' => $result->module_id, 'state' => $result->state, 'by' => $this->id($this->option('by')), 'order' => $order]);
        $this->info("Zuordnung {$result->id}: {$result->state}.".match ($result->state) {
            ClientBinding::REQUESTED => ' Wartet auf die zweite Person (approve, anderes Konto und anderes Kürzel).',
            ClientBinding::ENDED => ' Die Anwendung erhält kein Token mehr; ausgestellte laufen nach höchstens 5 Minuten ab.',
            ClientBinding::ACTIVE => ' Vermerke dieser Anwendung (ident:client) sind aufgehoben; hatte sie «link_email», jetzt der Stelle melden, die das Modul verantwortet (BETRIEB §9b).',
            default => '',
        });

        return self::SUCCESS;
    }

    private function binding(): ClientBinding
    {
        return ClientBinding::query()->findOrFail($this->id($this->argument('target')) ?? throw new ModelNotFoundException);
    }

    private function account(): Account
    {
        return Account::query()->findOrFail($this->id($this->option('by')) ?? throw new ModelNotFoundException);
    }

    /** Nur eine UUID gelangt ins Protokoll, nie freier Text. */
    private function id(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
