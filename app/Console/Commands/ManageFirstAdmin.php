<?php

namespace App\Console\Commands;

use App\Access\FirstAdmin;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\FirstAdminRequest;
use App\Models\Organization;
use App\Models\RoleAssignment;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Erster Organisations-Admin einer Schule (#36 T8, E54). Nur auf schriftlichen Auftrag der Schule.
 *
 *     php artisan ident:first-admin create --org=<ID> --account=<Konto-ID> --function="Präsidium der Schulpflege" \
 *         --channel=letter --order=SCH-2026-17      (zeigt den Link einmal; Kanal 1)
 *     php artisan ident:first-admin create --assignment=<Antrag auf org_admin> --function=… --channel=… --order=…
 *         (nur eine Admin-Person: Die vorgesetzte Stelle bestätigt den Antrag der Schule, #188)
 *     php artisan ident:first-admin code <Antrag> --channel=phone    (zeigt den Code einmal; Kanal 2, kurz gültig)
 *     php artisan ident:first-admin withdraw <Antrag>
 *     php artisan ident:first-admin list [--org=<ID>]
 *     php artisan ident:first-admin maintain        (täglich)
 */
final class ManageFirstAdmin extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:first-admin {action : create, code, withdraw, list, maintain} {request? : ID des Antrags}
        {--org= : Organisation} {--account= : vorgesehenes Konto} {--assignment= : offener Antrag auf org_admin statt --org und --account} {--function= : bestätigende Stelle als Funktion, nie ein Name}
        {--channel= : Kanal der Zustellung (mail, sms, letter, in_person, phone)}
        {--order= : Referenz des schriftlichen Auftrags der Schule} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Ersten Organisations-Admin erfassen und von der Schule bestätigen lassen (Link und Einmalcode)';

    public function handle(FirstAdmin $first): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        try {
            return match ((string) $this->argument('action')) {
                'create' => $this->create($first),
                'code' => $this->code($first),
                'withdraw' => $this->withdraw($first),
                'list' => $this->list(),
                'maintain' => $this->maintain($first),
                default => $this->reject('Unbekannte Aktion «'.$this->argument('action').'».'),
            };
        } catch (ProblemException $e) {
            $id = fn (mixed $value): ?string => is_string($value) && Str::isUuid($value) ? strtolower($value) : null;   // nie freier Text
            $this->audit('first_admin.'.$this->argument('action'), null, ['request_id' => $id($this->argument('request')),
                'organization' => $id($this->option('org')), 'account_id' => $id($this->option('account')), 'result' => 'denied']);

            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Organisation, Konto oder Antrag nicht gefunden.');
        } catch (QueryException) {
            return $this->reject('Eingabe ungültig (Datenbank hat sie abgewiesen).');   // ohne SQL-Text und Werte
        }
    }

    private function create(FirstAdmin $first): int
    {
        $order = (string) $this->option('order');
        if (preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            return $this->reject('--order fehlt: Referenz des schriftlichen Auftrags der Schule (1–100 Zeichen, keine Namen).');
        }
        $rest = [(string) $this->option('function'), (string) $this->option('channel'), $order, (string) $this->operatorId];
        ['request' => $request, 'token' => $token] = is_string($this->option('assignment'))
            ? $first->createFor(RoleAssignment::query()->findOrFail($this->uuid($this->option('assignment'))), ...$rest)
            : $first->create(Organization::query()->findOrFail($this->uuid($this->option('org'))), Account::query()->findOrFail($this->uuid($this->option('account'))), ...$rest);
        $this->audit('first_admin.create', (string) $request->organization_id, ['request_id' => $request->id, 'account_id' => $request->account_id,
            'channel' => $this->option('channel'), 'order' => $order]);
        $this->info("Antrag {$request->id}, gültig bis {$request->expires_at->format('Y-m-d H:i')} UTC.");
        $this->line('Link (nur jetzt sichtbar): '.route('first-admin').'#'.$token);
        $this->line('Den Code erst ausstellen, wenn die bestätigende Stelle bereit ist, und über einen anderen Kanal mitteilen (code)'.(FirstAdmin::codeByOther($request) ? ', durch eine andere Betreiberperson.' : '.'));

        return self::SUCCESS;
    }

    private function code(FirstAdmin $first): int
    {
        $request = $this->request();
        $code = $first->code($request, (string) $this->option('channel'), (string) $this->operatorId);
        $this->audit('first_admin.code', (string) $request->organization_id, ['request_id' => $request->id, 'channel' => $this->option('channel')]);
        $this->line("Einmalcode (nur jetzt sichtbar, 10 Minuten gültig): {$code}");

        return self::SUCCESS;
    }

    private function withdraw(FirstAdmin $first): int
    {
        $first->withdraw($this->request(), (string) $this->operatorId);
        $this->info('Antrag zurückgezogen; der Link gilt nicht mehr.');

        return self::SUCCESS;
    }

    private function list(): int
    {
        $org = is_string($this->option('org')) && $this->option('org') !== '' ? $this->uuid($this->option('org')) : null;
        $rows = FirstAdminRequest::query()->when($org !== null, fn ($q) => $q->where('organization_id', $org))->orderBy('created_at')->get();
        $this->audit('first_admin.list', $org, ['count' => $rows->count()]);   // zeigt Konto-IDs
        $this->table(['Antrag', 'Organisation', 'Konto', 'Bestätigende Stelle', 'Zustand', 'Gültig bis'], $rows->map(fn (FirstAdminRequest $r) => [
            $r->id, $r->organization_id, $r->account_id, $r->confirming_function, $r->state, $r->expires_at->format('Y-m-d H:i'),
        ])->all());

        return self::SUCCESS;
    }

    private function maintain(FirstAdmin $first): int
    {
        $r = $first->maintain((string) $this->operatorId);
        $this->info("Erster Organisations-Admin: {$r['expired']} Anträge verfallen, {$r['deleted']} gelöscht.");

        return self::SUCCESS;
    }

    private function request(): FirstAdminRequest
    {
        return FirstAdminRequest::query()->findOrFail($this->uuid($this->argument('request')));
    }

    /** Nur UUIDs an die Datenbank (PostgreSQL weist anderes mit einem Fehler ab). */
    private function uuid(mixed $value): string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : throw new ModelNotFoundException;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
