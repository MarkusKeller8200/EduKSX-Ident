<?php

namespace App\Console\Commands;

use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\PasskeyPolicy;
use App\Passkeys\EnforcementStates;
use App\Passkeys\PasskeyPolicies;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Passkey-Pflicht (#118, #130). Nur auf schriftlichen Auftrag der Schule.
 *
 *     php artisan ident:passkey status --org=<ID>|--platform          Stand der Pflicht, der Instanzen und Meldungen
 *     php artisan ident:passkey enable --org=<ID>|--platform [--grace=30] --ready --informed [--accept-modules] --order=…
 *     php artisan ident:passkey disable --org=<ID>|--platform --order=…
 *     php artisan ident:passkey exempt --account=<Konto> --days=90 --by=<Organisations-Admin> --mfa-enforced
 *     php artisan ident:passkey end-exemption --account=<Konto>
 *     php artisan ident:passkey exemption --account=<Konto>          Auskunft nach § 20 IDG
 *     php artisan ident:passkey acknowledge <Meldung> --by=<Organisations-Admin> --order=…
 *     php artisan ident:passkey read                                  alle 15 Minuten: Steckbriefe lesen
 *     php artisan ident:passkey expire                                stündlich: abgelaufene Ausnahmen löschen
 *     php artisan ident:passkey report                                Morgenbericht: Anzahl offener Meldungen
 */
final class ManagePasskeys extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:passkey {action : status, enable, disable, exempt, end-exemption, exemption, acknowledge, read, expire, report} {alert? : ID der Meldung}
        {--org= : Organisation} {--platform : Konten mit Plattformrolle} {--grace=30 : Frist in Tagen (7–90)}
        {--ready : bestätigt: ein Admin hat einen Passkey, beide Notfallkonten sind bereit (PP10)}
        {--informed : bestätigt: die Schule hat die Betroffenen über Pflicht, Frist und Einrichtung informiert (PP12)}
        {--accept-modules : bestätigt: in den genannten Modulen wirkt die Pflicht nicht (PD5)}
        {--mfa-enforced : bestätigt: der Anmeldedienst verlangt für alle Konten den zweiten Faktor (PM4)}
        {--account= : Konto (exempt, end-exemption)} {--days=90 : Dauer der Ausnahme in Tagen, höchstens 90} {--by= : handelndes Konto}
        {--order= : Referenz des schriftlichen Auftrags} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Passkey-Pflicht je Organisation, Ausnahmen und Stand der Durchsetzung je Modulinstanz';

    public function handle(PasskeyPolicies $policies, EnforcementStates $states): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $action = $this->argument('action');
        try {
            return match ($action) {
                'status' => $this->status($policies, $states),
                'enable' => $this->enable($policies, $states),
                'disable' => $this->disable($policies),
                'exempt' => $this->exempt($policies),
                'end-exemption' => $this->endExemption($policies),
                'exemption' => $this->exemption(),
                'acknowledge' => $this->acknowledge($policies),
                'read' => $this->read($states),
                'expire' => $this->expire($policies),
                'report' => $this->report(),
                default => $this->reject('Unbekannte Aktion.'),
            };
        } catch (ProblemException $e) {
            return $this->reject($e->getMessage());
        } catch (ModelNotFoundException) {
            return $this->reject('Organisation, Konto oder Meldung nicht gefunden; genau eines von --org und --platform angeben.');
        }
    }

    private function status(PasskeyPolicies $policies, EnforcementStates $states): int
    {
        $organization = $this->scope();
        $this->show($organization, $policies, $states);
        $policy = PasskeyPolicy::query()->where('scope', $organization === null ? PasskeyPolicy::PLATFORM : strtolower((string) $organization->id))->first();
        $this->line($policy === null || ! $policy->active ? 'Pflicht: aus' : "Pflicht: ein seit {$policy->enabled_at->format('Y-m-d H:i')} UTC, Frist {$policy->grace_days} Tage (privilegierte 7)");
        if ($organization !== null) {
            $exempt = DB::table('passkey_exemptions')->join('memberships', 'memberships.account_id', '=', 'passkey_exemptions.account_id')
                ->where('memberships.organization_id', $organization->id)->where('memberships.status', 'confirmed')->where('until', '>', now())->pluck('organizations')
                ->filter(fn (mixed $ids): bool => in_array(strtolower((string) $organization->id), (array) json_decode((string) $ids, true), true))->count();
            $this->line("Laufende Ausnahmen: {$exempt}");   // nur die Zahl (PP7)
            $alerts = DB::table('passkey_alerts')->join('module_instances', 'module_instances.id', '=', 'passkey_alerts.instance_id')
                ->where('organization_id', $organization->id)->whereNull('done_at')->orderBy('passkey_alerts.created_at')
                ->get(['passkey_alerts.id', 'module_instances.name', 'kind', 'state', 'passkey_alerts.created_at']);
            $this->table(['Offene Meldung', 'Instanz', 'Art', 'Stand', 'Seit'], $alerts->map(fn (object $a): array => [(string) $a->id, (string) $a->name,
                self::kind((string) $a->kind), EnforcementStates::LABELS[(string) $a->state] ?? '–', (string) $a->created_at])->all());
        }

        return self::SUCCESS;
    }

    private function enable(PasskeyPolicies $policies, EnforcementStates $states): int
    {
        $organization = $this->scope();
        $order = $this->order();
        if ($order === null) {
            return self::FAILURE;
        }
        foreach (['ready' => 'ein Admin hat einen Passkey, und beide Notfallkonten sind bereit (PP10)', 'informed' => 'die Betroffenen sind informiert (PP12)'] as $flag => $text) {
            if ($this->option($flag) !== true) {
                return $this->reject("--{$flag} fehlt: bestätigen, dass {$text}.");
            }
        }
        $this->show($organization, $policies, $states);
        $policy = $policies->enable($organization, (int) $this->option('grace'), $this->option('accept-modules') === true, $order, (string) $this->operatorId);
        $this->audit('passkey_duty.confirmed', $organization?->id, ['order' => $order, 'ready' => true, 'informed' => true, 'accept_modules' => $this->option('accept-modules') === true]);
        $this->info("Pflicht eingeschaltet; Frist {$policy->grace_days} Tage ab {$policy->enabled_at->format('Y-m-d')}, privilegierte Konten 7 Tage. Schule schriftlich informieren.");

        return self::SUCCESS;
    }

    private function disable(PasskeyPolicies $policies): int
    {
        $organization = $this->scope();
        $order = $this->order();
        if ($order === null) {
            return self::FAILURE;
        }
        $policies->disable($organization, $order, (string) $this->operatorId);
        $this->info('Pflicht ausgeschaltet. Die Schule über ihre Funktionsadresse schriftlich informieren.');

        return self::SUCCESS;
    }

    private function exempt(PasskeyPolicies $policies): int
    {
        if ($this->option('mfa-enforced') !== true) {
            return $this->reject('--mfa-enforced fehlt: bestätigen, dass der Anmeldedienst für alle Konten den zweiten Faktor verlangt (PM4). Notfallkonten erhalten nie eine Ausnahme.');
        }
        $until = $policies->exempt($this->account('account'), (int) $this->option('days'), $this->account('by'), (string) $this->operatorId);
        $this->info("Ausnahme gilt bis {$until->format('Y-m-d')}. Die betroffene Person und die Funktionsadresse der Schule informieren, ohne einen Grund zu nennen.");

        return self::SUCCESS;
    }

    private function endExemption(PasskeyPolicies $policies): int
    {
        $this->info($policies->endExemption($this->account('account'), (string) $this->operatorId) ? 'Ausnahme beendet.' : 'Keine Ausnahme vorhanden.');

        return self::SUCCESS;
    }

    /** Eine Ausnahme für die Auskunft an die betroffene Person; jeder Abruf steht im Sicherheitsprotokoll. */
    private function exemption(): int
    {
        $account = $this->account('account');
        $row = DB::table('passkey_exemptions')->where('account_id', $account->id)->first(['until', 'organizations', 'operator', 'granted_by', 'created_at']);
        $this->audit('passkey_exemption.viewed', null, ['account_id' => $account->id]);
        if ($row === null) {
            $this->line('Keine Ausnahme.');

            return self::SUCCESS;
        }
        $names = Organization::query()->whereIn('id', (array) json_decode((string) $row->organizations, true))->orderBy('name')->pluck('name')->implode(', ');
        $this->line("Ausnahme seit {$row->created_at} UTC, bis {$row->until} UTC.");
        $this->line("Für: {$names}");
        $this->line('Erteilt durch Konto '.($row->granted_by ?? '(gelöscht)').", ausgeführt vom Betrieb ({$row->operator}).");

        return self::SUCCESS;
    }

    private function acknowledge(PasskeyPolicies $policies): int
    {
        $order = $this->order();
        $id = $this->argument('alert');
        if ($order === null || ! is_string($id) || ! Str::isUuid($id)) {
            return $this->reject('Meldung und --order angeben.');
        }
        $policies->acknowledge(strtolower($id), $this->account('by'), $order, (string) $this->operatorId);
        $this->info('Zur Kenntnis genommen.');

        return self::SUCCESS;
    }

    private function read(EnforcementStates $states): int
    {
        $r = $states->run();
        $this->info("Steckbriefe gelesen: {$r['read']}, nicht lesbar: {$r['failed']}, offene Meldungen: {$r['open']}.");

        return self::SUCCESS;
    }

    private function expire(PasskeyPolicies $policies): int
    {
        $this->info($policies->expire((string) $this->operatorId).' Ausnahme(n) beendet.');

        return self::SUCCESS;
    }

    private function report(): int
    {
        $open = DB::table('passkey_alerts')->whereNull('done_at')->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->map(fn ($n): int => (int) $n)->all();
        if ($open !== []) {
            Log::error('ident.passkeys.open', $open);   // nur Anzahlen
        }
        $this->info('Offene Meldungen: '.array_sum($open).'.');

        return self::SUCCESS;
    }

    private function show(?Organization $organization, PasskeyPolicies $policies, EnforcementStates $states): void
    {
        $instances = ModuleInstance::query()->with('module')->when($organization !== null, fn ($q) => $q->whereHas('organizations', fn ($q) => $q->whereKey($organization?->id)))
            ->orderBy('name')->get();
        foreach ($instances as $instance) {
            $states->refresh($instance);
        }
        $this->table(['Instanz', 'Modul', 'Durchsetzung (Angabe des Moduls)'], $instances->map(fn (ModuleInstance $i): array => [$i->name, $i->module->module_key,
            EnforcementStates::describe($i)])->all());
        if ($organization !== null) {
            $this->line('Konten ohne Rolle (fallen unter die Pflicht, auch wenn es Lernende sind): '.$policies->withoutRole($organization));
        }
    }

    private static function kind(string $kind): string
    {
        return ['lowered' => 'Durchsetzung zurückgenommen', 'unreachable' => 'über 7 Tage nicht erreichbar',
            'unreachable_long' => 'über 90 Tage nicht erreichbar: Stand weiter gelten lassen oder Instanz entfernen',
            'not_enforcing' => 'neu zugeordnet, setzt nicht durch'][$kind] ?? $kind;
    }

    /** Organisation oder null für die Plattform; genau eines von beiden. */
    private function scope(): ?Organization
    {
        $org = $this->option('org');
        $platform = $this->option('platform') === true;
        if ($platform === is_string($org)) {
            throw new ModelNotFoundException;
        }

        return $platform ? null : Organization::query()->findOrFail($this->uuid($org));
    }

    private function order(): ?string
    {
        $order = $this->option('order');
        if (! is_string($order) || preg_match(RoleAssignments::REFERENCE, $order) !== 1) {
            $this->error('--order fehlt: Referenz des schriftlichen Auftrags (1–100 Zeichen, keine Namen).');

            return null;
        }

        return $order;
    }

    private function account(string $option): Account
    {
        return Account::query()->findOrFail($this->uuid($this->option($option)));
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
