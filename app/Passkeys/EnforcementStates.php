<?php

namespace App\Passkeys;

use App\Accounts\RegisterGuard;
use App\Models\ConnectedModule;
use App\Models\ModuleInstance;
use App\Models\PasskeyPolicy;
use App\Modules\ManifestFetcher;
use App\Modules\ModuleRejected;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stand der Passkey-Durchsetzung je Instanz (#130; KONZEPT-ANMELDUNG PD1 bis PD9): liest `auth.passkey_enforcement` aus
 * dem Steckbrief, entscheidet, welche Clients das Merkmal erhalten, und meldet Rückfälle. Der Stand ist eine
 * Selbstauskunft des Moduls (PD8): Er ändert nie, ob ein Konto unter der Pflicht steht. Im Zweifel liefert Ident.
 */
final class EnforcementStates
{
    /** Aufhören erst nach zwei Lesungen in diesem Abstand (PD7). */
    public const CONFIRM_MINUTES = 15;

    public const NEEDS = ['ready', 'on'];

    public const LABELS = ['on' => 'meldet: setzt die Pflicht durch', 'ready' => 'meldet: bereit, setzt noch nicht durch',
        'off' => 'meldet: setzt die Pflicht nicht durch', 'none' => 'kennt die Pflicht nicht'];

    private const RETENTION_MONTHS = 12;

    public function __construct(private readonly ManifestFetcher $fetcher) {}

    /** Erhält dieser Client das Merkmal (PD6)? Unbekannt, nie gelesen oder seit einer Rücksicherung ungelesen: ja. */
    public function delivers(?string $clientId, ?ConnectedModule $module): bool
    {
        if (! (bool) config('ident.passkeys.per_client', false) || $clientId === null || $module === null) {
            return true;
        }
        // am Client des Moduls hängen auch die Instanzen ohne eigenen Client: es genügt, dass eine das Merkmal braucht
        $instances = ModuleInstance::query()->where('oidc_client_id', $clientId)
            ->when($module->oidc_client_id === $clientId, fn ($q) => $q->orWhere(fn ($q) => $q->where('module_id', $module->id)->whereNull('oidc_client_id')))->get();
        $epoch = self::epoch();

        return $instances->isEmpty() || $instances->contains(fn (ModuleInstance $i): bool => $i->passkey_delivers || $i->passkey_epoch !== $epoch);
    }

    /** Steckbrief lesen; false, wenn nicht erreichbar oder ungültig (der letzte Stand gilt weiter). */
    public function read(ModuleInstance $instance): bool
    {
        $now = Carbon::now();
        try {
            $manifest = $this->fetcher->fetch($instance->module->module_key, $instance->base_url ?? $instance->module->base_url);
        } catch (ModuleRejected) {
            ModuleInstance::query()->whereKey($instance->id)->update(['passkey_tried_at' => $now]);
            $instance->refresh();

            return false;
        }
        $auth = is_array($manifest['auth'] ?? null) ? $manifest['auth'] : [];
        $state = is_string($auth['passkey_enforcement'] ?? null) ? $auth['passkey_enforcement'] : 'none';
        DB::transaction(function () use ($instance, $state, $now): void {
            $row = ModuleInstance::query()->whereKey($instance->id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $before = $row->passkey_state;
            $needed = in_array($state, self::NEEDS, true);
            $lowered = $needed ? null : ($row->passkey_lowered_at ?? $now);
            $delivers = $needed || ($row->passkey_delivers && $lowered > $now->copy()->subMinutes(self::CONFIRM_MINUTES));
            $row->forceFill(['passkey_state' => $state, 'passkey_read_at' => $now, 'passkey_tried_at' => $now, 'passkey_lowered_at' => $lowered,
                'passkey_delivers' => $delivers, 'passkey_epoch' => self::epoch()])->save();
            if ($before !== null && $before !== $state) {
                Log::info('ident.passkeys.state', ['instance_id' => $row->id, 'before' => $before, 'after' => $state]);
            }
            if ($before === 'on' && $state !== 'on' || $before === 'ready' && ! $needed) {
                $this->alert($row, 'lowered', $state);
            }
        });
        $instance->refresh();

        return true;
    }

    /** Von Hand oder vor einer Anzeige: höchstens einmal je Minute und Instanz (PD4). */
    public function refresh(ModuleInstance $instance): void
    {
        if ($instance->passkey_tried_at === null || $instance->passkey_tried_at <= Carbon::now()->subMinute()) {
            $this->read($instance);
        }
    }

    /** Seit dem letzten Einschalten zugeordnete Instanz, die gelesen ist und nicht durchsetzt (PD9): je Zuordnung einmal melden. */
    public function reportNew(ModuleInstance $instance): void
    {
        if ($instance->passkey_state === null || $instance->passkey_state === 'on') {
            return;
        }
        if (DB::table('passkey_alerts')->where('instance_id', $instance->id)->where('kind', 'lowered')->whereNull('done_at')->exists()) {
            return;   // der Rückfall ist schon gemeldet
        }
        // ältere Zuordnungen nicht mehr: Ihre erledigte Meldung kann schon gelöscht sein
        foreach (DB::table('module_instance_organizations')->join('passkey_policies', 'passkey_policies.organization_id', '=', 'module_instance_organizations.organization_id')
            ->where('instance_id', $instance->id)->where('active', true)->whereColumn('module_instance_organizations.created_at', '>', 'passkey_policies.updated_at')
            ->where('module_instance_organizations.created_at', '>', Carbon::now()->subMonths(self::RETENTION_MONTHS - 1))
            ->get(['module_instance_organizations.organization_id', 'module_instance_organizations.created_at']) as $row) {
            $this->alert($instance, 'not_enforcing', $instance->passkey_state, (string) $row->organization_id, Carbon::parse($row->created_at));
        }
    }

    /**
     * Alle Instanzen lesen, nicht erreichbare melden, alte Meldungen löschen.
     *
     * @return array{read: int, failed: int, open: int}
     */
    public function run(): array
    {
        $now = Carbon::now();
        $result = ['read' => 0, 'failed' => 0, 'open' => 0];
        foreach (ModuleInstance::query()->with('module')->orderBy('name')->get() as $instance) {
            if (! $instance->module->active) {
                continue;
            }
            if ($this->read($instance)) {
                $this->reportNew($instance);
                $result['read']++;

                continue;
            }
            $result['failed']++;
            $since = $instance->passkey_read_at ?? $instance->getAttribute('created_at');
            foreach (['unreachable' => 7, 'unreachable_long' => 90] as $kind => $days) {
                if ($since instanceof Carbon && $since < $now->copy()->subDays($days)) {
                    $this->alert($instance, $kind, $instance->passkey_state, since: $since);
                }
            }
        }
        DB::table('passkey_alerts')->where('done_at', '<', $now->copy()->subMonths(self::RETENTION_MONTHS))->delete();
        $result['open'] = DB::table('passkey_alerts')->whereNull('done_at')->count();

        return $result;
    }

    /** Stand in Worten (PD5), nie als geprüfte Tatsache (PD8). */
    public static function describe(ModuleInstance $instance): string
    {
        $label = self::LABELS[(string) $instance->passkey_state] ?? 'noch nie gelesen';

        return self::unreachable($instance) ? 'nicht erreichbar seit '.($instance->passkey_read_at === null ? 'Beginn' : $instance->passkey_read_at->format('Y-m-d H:i').' UTC')." (zuletzt: {$label})" : $label;
    }

    /** Ist der letzte Versuch gescheitert? Dann gilt der zuletzt gelesene Stand weiter. */
    public static function unreachable(ModuleInstance $instance): bool
    {
        return $instance->passkey_tried_at !== null && ($instance->passkey_read_at === null || $instance->passkey_tried_at > $instance->passkey_read_at);
    }

    /** Ändert sich mit einer Rücksicherung (`state_id`) und mit der Fassung von Ident: dann zuerst neu lesen (PD7). */
    public static function epoch(): string
    {
        return hash('sha256', RegisterGuard::stateId().'|'.trim((string) @file_get_contents(base_path('VERSION'))));
    }

    /** Je Organisation mit eingeschalteter Pflicht eine offene Meldung; Nichterreichbarkeit je Ausfall einmal. */
    private function alert(ModuleInstance $instance, string $kind, ?string $state, ?string $organizationId = null, ?Carbon $since = null): void
    {
        DB::transaction(function () use ($instance, $kind, $state, $organizationId, $since): void {
            ModuleInstance::query()->whereKey($instance->id)->lockForUpdate()->first();   // nie doppelt melden (zwei Instanzen von Ident)
            $this->insertAlerts($instance, $kind, $state, $organizationId, $since);
        });
    }

    private function insertAlerts(ModuleInstance $instance, string $kind, ?string $state, ?string $organizationId, ?Carbon $since): void
    {
        $organizations = PasskeyPolicy::query()->where('active', true)
            ->whereIn('organization_id', $organizationId !== null ? [$organizationId] : $instance->organizationIds())->pluck('organization_id');
        foreach ($organizations as $id) {
            $known = DB::table('passkey_alerts')->where('organization_id', $id)->where('instance_id', $instance->id)->where('kind', $kind)
                ->where(fn ($q) => $since === null ? $q->whereNull('done_at') : $q->whereNull('done_at')->orWhere('created_at', '>=', $since))->exists();
            if (! $known) {
                DB::table('passkey_alerts')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $id, 'instance_id' => $instance->id,
                    'kind' => $kind, 'state' => $state, 'created_at' => Carbon::now()]);
            }
        }
    }
}
