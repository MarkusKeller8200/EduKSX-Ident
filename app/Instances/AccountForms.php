<?php

namespace App\Instances;

use App\Access\AccessProposals;
use App\Audit\OperatorLog;
use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Form des Bestandsabgleichs je Instanz (#169, KONZEPT-BESTANDSABGLEICH BA17, §4.1): mit Organisation oder je Konto. Einzige
 * Stelle, die sie ändert, immer mit Antrag und zweiter Person (anderes Konto, anderes Betreiberkürzel).
 *
 * Könnte ein Modul beide Formen verwenden, liesse sich aus dem Vergleich der Antworten die Schule einer Person ableiten.
 * Darum gilt für dieselbe Organisation und dasselbe Modul nur eine Form, auch über mehrere Instanzen, und zurück zu «mit
 * Organisation» geht es nur mit der ausdrücklichen Angabe, dass das Modul die Schule beim Konto speichert.
 */
final class AccountForms
{
    public const SCOPE = 'ident:accounts.status';

    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    public function request(ModuleInstance $instance, string $form, bool $storesOrganization, Account $by, string $operator): ModuleInstance
    {
        return $this->change($instance, function (ModuleInstance $i) use ($form, $storesOrganization, $by, $operator): void {
            ActingAccount::assert($by, 'invalid_account_form');
            if (! in_array($form, [ModuleInstance::FORM_ORGANIZATION, ModuleInstance::FORM_ACCOUNT], true)) {
                $this->refuse('Form unbekannt: organization oder account.');
            }
            if ($i->form_request !== null) {
                $this->refuse('Für diese Instanz ist schon ein Antrag offen.');
            }
            if ($i->account_form === $form) {
                $this->refuse('Die Instanz verwendet diese Form schon.');
            }
            if ($form === ModuleInstance::FORM_ORGANIZATION && ! $storesOrganization) {
                $this->refuse('Zurück zur Abfrage mit Organisation nur, wenn das Modul die Schule beim Konto speichert (BA17): mit --stores-organization bestätigen.');
            }
            self::assertOneForm($i, $form, $i->organizationIds());
            $this->assertNoProposals($i, $form);
            $i->forceFill(['form_request' => $form, 'form_requested_by' => $by->id, 'form_requested_operator' => $operator, 'form_requested_at' => Carbon::now()])->save();
        });
    }

    public function approve(ModuleInstance $instance, Account $by, string $operator): ModuleInstance
    {
        return $this->change($instance, function (ModuleInstance $i) use ($by, $operator): void {
            ActingAccount::assert($by, 'invalid_account_form');
            $form = $i->form_request ?? $this->refuse('Für diese Instanz ist kein Antrag offen.');
            if ($i->form_requested_by === null) {
                $this->refuse('Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).');
            }
            if ($by->id === $i->form_requested_by || OperatorLog::same($operator, $i->form_requested_operator)) {
                $this->refuse('Bestätigen muss eine zweite Person mit eigenem Konto und eigenem Kürzel (BA17).');
            }
            self::assertOneForm($i, $form, $i->organizationIds());
            $this->assertNoProposals($i, $form);
            $i->forceFill(['account_form' => $form, ...self::closed()])->save();
            ConnectedModule::query()->whereKey($i->module_id)->update(['account_form' => $form]);
            if ($form === ModuleInstance::FORM_ACCOUNT) {
                // ohne Schule beim Konto keine Vergabe im Modul (#183, VM8); zurück braucht es eine neue Freigabe der Schule
                foreach (AccessConfiguration::query()->where('module_id', $i->module_id)->whereNotNull('assignable_release')->orderBy('id')->lockForUpdate()->get() as $configuration) {
                    $roles = $configuration->assignable_release['roles'] ?? [];
                    $configuration->forceFill(['assignable_release' => null])->save();
                    OperatorLog::record($operator, 'access_config.assignable_withdrawn', $configuration->organization_id, ['configuration_id' => $configuration->id, 'version' => $configuration->version, 'roles' => $roles]);
                }
                // ebenso keine Übergabe bisheriger Rollen (#246, UE5): offene Übergaben und Vorschläge sind damit gelöscht
                foreach (DB::table('access_proposal_openings')->where('module_id', $i->module_id)->orderBy('organization_id')->pluck('organization_id') as $organizationId) {
                    AccessProposals::shut((string) $organizationId, $i->module_id);
                    OperatorLog::record($operator, 'proposal.shut', (string) $organizationId, ['module' => $i->module->module_key, 'cause' => 'account_form']);
                }
            }
        });
    }

    public function reject(ModuleInstance $instance): ModuleInstance
    {
        return $this->change($instance, function (ModuleInstance $i): void {
            if ($i->form_request === null) {
                $this->refuse('Für diese Instanz ist kein Antrag offen.');
            }
            $i->forceFill(self::closed())->save();
        });
    }

    /** Verfallene Anträge schliessen (täglich). */
    public function expire(string $operator): int
    {
        $expired = 0;
        foreach (ModuleInstance::query()->where('form_requested_at', '<', Carbon::now()->subDays(self::REQUEST_DAYS))->orderBy('id')->get() as $instance) {
            try {
                $this->reject($instance);
            } catch (ProblemException) {
                continue;   // inzwischen entschieden
            }
            OperatorLog::record($operator, 'instance.form_expired', null, ['instance_id' => $instance->id]);
            $expired++;
        }

        return $expired;
    }

    /**
     * Form einer neuen Instanz: die zuletzt von zwei Personen bestätigte des Moduls, auch wenn deren Instanz entfernt ist.
     * Sperrt das Modul, damit bis zum Ende der Transaktion niemand eine andere bestätigt.
     */
    public static function initial(string $moduleId): string
    {
        return self::lock($moduleId)->account_form;
    }

    /** Reihe aller Schritte, die Form oder Organisationen der Instanzen eines Moduls ändern; das Modul zuerst. */
    public static function lock(string $moduleId): ConnectedModule
    {
        $module = ConnectedModule::query()->whereKey($moduleId)->lockForUpdate()->sole();
        ModuleInstance::query()->where('module_id', $moduleId)->orderBy('id')->lockForUpdate()->get(['id']);

        return $module;
    }

    /**
     * Keine zweite Instanz desselben Moduls darf für dieselbe Organisation in der anderen Form fragen.
     *
     * @param  list<string>  $organizationIds
     */
    public static function assertOneForm(ModuleInstance $instance, string $form, array $organizationIds): void
    {
        if (! in_array(self::SCOPE, $instance->serviceAccount->scopes, true)) {
            return;
        }
        $conflict = ModuleInstance::query()->with('serviceAccount')->whereKeyNot($instance->id)->where('module_id', $instance->module_id)->where('account_form', '!=', $form)
            ->whereHas('organizations', fn ($q) => $q->whereIn('organizations.id', $organizationIds))->orderBy('id')->get()
            ->first(fn (ModuleInstance $other): bool => in_array(self::SCOPE, $other->serviceAccount->scopes, true));
        if ($conflict !== null) {
            throw new ProblemException(422, 'invalid_account_form', "Die Instanz «{$conflict->name}» desselben Moduls fragt für eine dieser Organisationen in der anderen Form (BA17).");
        }
    }

    /** Ohne Schule beim Konto darf keine Instanz des Moduls den Scope der Übergabe haben (#246, UE5); das Token endet mit der Instanz. */
    private function assertNoProposals(ModuleInstance $instance, string $form): void
    {
        $holder = $form !== ModuleInstance::FORM_ACCOUNT ? null : ModuleInstance::query()->with('serviceAccount')->where('module_id', $instance->module_id)->orderBy('name')->get()
            ->first(fn (ModuleInstance $i): bool => in_array(ModuleInstances::PROPOSALS, $i->serviceAccount->scopes, true));
        if ($holder !== null) {
            $this->refuse("Zuerst die Instanz «{$holder->name}» entfernen: Ohne Schule beim Konto übergibt das Modul keine Rollen (UE5).");
        }
    }

    /** @return array<string, null> */
    private static function closed(): array
    {
        return ['form_request' => null, 'form_requested_by' => null, 'form_requested_operator' => null, 'form_requested_at' => null];
    }

    /** @param  callable(ModuleInstance): mixed  $step */
    private function change(ModuleInstance $instance, callable $step): ModuleInstance
    {
        return DB::transaction(function () use ($instance, $step): ModuleInstance {
            // alle Instanzen des Moduls: die Prüfung auf eine Form gilt auch bei gleichzeitigen Schritten
            self::lock($instance->module_id);
            $current = ModuleInstance::query()->with('serviceAccount')->find($instance->id) ?? $this->refuse('Die Instanz gibt es nicht mehr.');
            $step($current);

            return $current;
        });
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_account_form', $message);
    }

    /**
     * Führt das Modul die Schule beim Konto? Mit der Form «je Konto» einer Instanz nicht (BA17); dann ist auch die Vergabe von
     * Rollen im Modul ausgeschlossen, weil das Modul daraus die Schule je Konto ableiten könnte (#183, KONZEPT-ROLLEN §8m VM8).
     */
    public static function knowsSchool(ConnectedModule $module): bool
    {
        return $module->account_form !== ModuleInstance::FORM_ACCOUNT
            && ModuleInstance::query()->where('module_id', $module->id)->where('account_form', ModuleInstance::FORM_ACCOUNT)->doesntExist();
    }
}
