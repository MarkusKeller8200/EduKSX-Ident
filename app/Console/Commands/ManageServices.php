<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Access\ServiceGrants;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\ServiceGrant;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Problem\ProblemException;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Rechte der Dienste für Zugriffstoken (#132), auf schriftlichen Auftrag. Das Dienstkonto und sein Geheimnis entstehen
 * in Zitadel (BETRIEB §14a); Ident kennt nur die Kennung.
 *
 *     php artisan ident:service request <name> --subject=<Benutzer-ID in Zitadel> --module=registry --org=<ID> \
 *         --scope=registry:locations.read --until=2027-06-30T00:00:00Z --by=<Konto-ID> --order=BETR-2026-9 \
 *         --purpose="Standorte abgleichen" --responsible=<Konto-ID>
 *     … --platform statt --org=<ID> für den Plattformkontext
 *     php artisan ident:service approve <Eintrag> --by=<Konto-ID> --order=… [--release=<Freigabe der ADV>]
 *     php artisan ident:service resume <Eintrag> --by=<Konto-ID> --order=…
 *     php artisan ident:service reject|suspend|revoke <Eintrag> --order=…
 *     php artisan ident:service responsible <Eintrag> --responsible=<Konto-ID> --by=<Konto-ID> --order=…   neue verantwortliche Person
 *     php artisan ident:service rotated <Eintrag> --order=…   Wechsel des Geheimnisses in Zitadel festhalten
 *     php artisan ident:service list | maintain
 */
final class ManageServices extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:service {action : request, approve, reject, suspend, resume, revoke, responsible, rotated, list, maintain}
        {grant? : ID des Eintrags; bei request der technische Name des Dienstes}
        {--subject= : Benutzer-ID des Dienstkontos in Zitadel} {--module= : Zielmodul} {--org= : Organisation (ID)}
        {--platform : Plattformkontext statt einer Organisation} {--scope=* : Scope des Zielmoduls}
        {--until= : Ende, exklusiv (UTC, ISO 8601; höchstens 12 Monate, privilegiert 90 Tage)}
        {--by= : Konto der handelnden Person} {--purpose= : Zweck des Dienstes, ohne Namen von Personen}
        {--responsible= : Konto der Person, die für den Dienst verantwortlich ist} {--release= : Referenz der Freigabe durch die ADV des Moduls (Fachrechte)}
        {--order= : Referenz des Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Rechte der Dienste für Zugriffstoken beantragen, bestätigen, sperren und entziehen';

    public function handle(ServiceGrants $grants): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $action = (string) $this->argument('action');
        if ($action === 'maintain') {
            return $this->maintain($grants);
        }
        if ($action === 'list') {
            return $this->list();
        }
        $order = (string) $this->option('order');
        $release = $this->option('release');
        $release = is_string($release) && $release !== '' ? $release : null;
        foreach (['--order' => $order, '--release' => $release] as $name => $value) {
            if ($value !== null && preg_match(RoleAssignments::REFERENCE, $value) !== 1) {
                return $this->reject("{$name} fehlt oder ist ungültig: Referenz (1–100 Zeichen, keine Namen).");
            }
        }
        $operator = (string) $this->operatorId;
        try {
            $result = match ($action) {
                'request' => $grants->request($this->module(), $this->organization(), (string) $this->argument('grant'), (string) $this->option('subject'),
                    array_values(array_filter((array) $this->option('scope'), 'is_string')), $this->until(), $this->account(), $order, $operator,
                    (string) $this->option('purpose'), $this->account('responsible')),
                'approve' => $grants->approve($this->grant(), $this->account(), $release, $order, $operator),
                'resume' => $grants->resume($this->grant(), $this->account(), $order, $operator),
                'reject' => $grants->reject($this->grant(), $order, $operator),
                'suspend' => $grants->suspend($this->grant(), $order, $operator),
                'revoke' => $grants->revoke($this->grant(), $order, $operator),
                'responsible' => $grants->assign($this->grant(), $this->account('responsible'), $this->account()),
                'rotated' => $this->grant(),   // nur festhalten: Das Geheimnis kennt Ident nie
                default => null,
            };
        } catch (ProblemException $e) {
            $this->audit("service_grant.{$action}", null, ['grant_id' => $this->id($this->argument('grant')), 'by' => $this->id($this->option('by')), 'responsible' => $this->id($this->option('responsible')), 'result' => 'denied', 'order' => $order]);

            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Modul, Organisation, Konto oder Eintrag nicht gefunden.');
        } catch (QueryException) {
            return $this->reject('Eingabe ungültig (Datenbank hat sie abgewiesen).');   // ohne SQL-Text und Werte
        }
        if ($result === null) {
            return $this->reject("Unbekannte Aktion «{$action}».");
        }
        $this->audit("service_grant.{$action}", $result->organization_id, ['grant_id' => $result->id, 'name' => $result->name, 'module' => $result->module->module_key,
            'scopes' => $result->scopes, 'state' => $result->state, 'valid_until' => $result->valid_until->format('Y-m-d\TH:i:s\Z'), 'by' => $this->id($this->option('by')), 'responsible' => $result->responsible_id, 'release' => $result->release_reference, 'order' => $order]);
        $this->info("Dienst {$result->name}, Eintrag {$result->id}: {$result->state}.".match (true) {
            $result->state === RoleAssignment::REQUESTED => ' Wartet auf die zweite Person (approve, anderes Konto und anderes Kürzel).',
            in_array($action, ['suspend', 'revoke'], true) => ' Schon ausgestellte Tokens laufen nach höchstens 5 Minuten ab.',
            default => '',
        });

        return self::SUCCESS;
    }

    private function maintain(ServiceGrants $grants): int
    {
        $r = $grants->maintain((string) $this->operatorId);
        // Morgenbericht: nur Anzahlen, keine Kennungen
        $open = array_filter(['requests' => $r['requests'], 'expiring' => $r['expiring'], 'responsible' => $r['responsible']]);
        if ($open !== []) {
            Log::error('ident.service_grants.open', $open);
        }
        $this->info("Dienste: {$r['requests']} Anträge offen, {$r['expiring']} enden in ".ServiceGrants::WARN_DAYS." Tagen; {$r['expired']} Anträge verfallen, {$r['ended']} abgelaufen, {$r['deleted']} gelöscht; {$r['responsible']} ohne wirksame verantwortliche Person, {$r['suspended']} deshalb gesperrt.");

        return self::SUCCESS;
    }

    private function list(): int
    {
        $rows = ServiceGrant::query()->with('module')->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->orderBy('name')->orderBy('created_at')->get();
        $this->table(['Eintrag', 'Dienst', 'Dienstkonto', 'Modul', 'Organisation', 'Scopes', 'Zweck', 'Verantwortlich', 'Zustand', 'Bis', 'Zuletzt ausgestellt'], $rows->map(fn (ServiceGrant $g) => [
            $g->id, $g->name, $g->subject, $g->module->module_key, $g->organization_id ?? 'Plattform', implode(' ', $g->scopes), $g->purpose ?? '–',
            ($g->responsible_id ?? '–').($g->responsible_lost_at === null ? '' : ' (ohne Zugang seit '.$g->responsible_lost_at->format('Y-m-d').')'), $g->state,
            $g->valid_until->format('Y-m-d\TH:i\Z'), $g->last_issued_on === null ? '–' : substr($g->last_issued_on, 0, 10),
        ])->all());

        return self::SUCCESS;
    }

    private function module(): ConnectedModule
    {
        return ConnectedModule::findByKey((string) $this->option('module')) ?? throw new ModelNotFoundException;
    }

    /** Organisation oder ausdrücklich die Plattform; ein vergessenes `--org` darf nie zur Plattform werden. */
    private function organization(): ?Organization
    {
        $given = $this->option('org');
        if (($given !== null) === (bool) $this->option('platform')) {
            throw new ProblemException(422, 'invalid_service_grant', 'Genau eine Angabe nötig: --org=<ID> oder --platform.');
        }

        return $given === null ? null : Organization::query()->findOrFail($this->uuid($given));
    }

    private function grant(): ServiceGrant
    {
        return ServiceGrant::query()->findOrFail($this->uuid($this->argument('grant')));
    }

    private function account(string $option = 'by'): Account
    {
        return Account::query()->findOrFail($this->uuid($this->option($option)));
    }

    /** Nur eine UUID gelangt ins Protokoll, nie freier Text. */
    private function id(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    private function uuid(mixed $value): string
    {
        return $this->id($value) ?? throw new ModelNotFoundException;
    }

    private function until(): DateTimeImmutable
    {
        $value = $this->option('until');
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?Z$/', $value) === 1) {
            try {
                return new DateTimeImmutable($value, new DateTimeZone('UTC'));
            } catch (Exception) {
                // unten abweisen
            }
        }

        throw new ProblemException(422, 'invalid_service_grant', '--until in UTC angeben, z. B. 2027-06-30T00:00:00Z (Rechte eines Dienstes sind immer befristet).');
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
