<?php

namespace App\Http\Controllers\Portal;

use App\Models\ModuleInstance;
use App\Models\PasskeyPolicy;
use App\Passkeys\EnforcementStates;
use App\Portal\PortalDates;
use App\Portal\PortalRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Passkey-Pflicht der Schule (#262, KONZEPT-ANMELDUNG PD4, PD5): je Instanz, was das Modul über sich meldet, nie als geprüfte
 * Tatsache (PD8). Ein- und Ausschalten bleibt beim Betrieb, auf schriftlichen Auftrag und mit der Bestätigung nach PD5
 * (`ident:passkey`). Die Seite nennt keine Personen und keine Zahlen zu Konten.
 */
final class PasskeysController extends PortalController
{
    /** So lange liest ein Aufruf höchstens; weitere Instanzen zeigen den gespeicherten Stand mit Zeitpunkt. */
    private const SECONDS = 8;

    public function index(EnforcementStates $states): Response
    {
        $instances = $this->instances();
        $this->read($instances, $states);
        $policies = PasskeyPolicy::query()->where('active', true)->where(fn ($q) => $q->where('organization_id', $this->context->organizationId())->orWhere('scope', PasskeyPolicy::PLATFORM))->get();
        $own = $policies->firstWhere('organization_id', $this->context->organizationId());
        $alerts = DB::table('passkey_alerts')->where('organization_id', $this->context->organizationId())->whereNull('done_at')->pluck('instance_id')->flip();

        return Inertia::render('school/passkeys', [
            'active' => $own !== null,
            'since' => PortalDates::show($own?->enabled_at),
            'instances' => $instances->map(fn (ModuleInstance $i): array => ['id' => $i->id, 'module' => PortalRoles::moduleName($i->module), 'name' => $i->name,
                'state' => isset(EnforcementStates::LABELS[(string) $i->passkey_state]) ? $i->passkey_state : 'unread',
                'read_at' => self::time($i->passkey_read_at), 'unreachable' => EnforcementStates::unreachable($i), 'alert' => $alerts->has($i->id)])->all(),
        ]);
    }

    public function refresh(EnforcementStates $states): RedirectResponse
    {
        return $this->attempt('passkey.refresh', function () use ($states): string {
            $instances = $this->instances();
            $this->read($instances, $states);
            $this->context->record('passkey.refreshed', null, ['instances' => $instances->count()]);

            return 'Stand gelesen. Jedes Modul wird höchstens einmal pro Minute gefragt.';
        });
    }

    /** @return Collection<int, ModuleInstance> */
    private function instances(): Collection
    {
        return ModuleInstance::query()->with('module')->whereHas('organizations', fn ($q) => $q->whereKey($this->context->organizationId()))
            ->whereHas('module', fn ($q) => $q->where('active', true))->orderBy('name')->get();
    }

    /** @param  Collection<int, ModuleInstance>  $instances */
    private function read(Collection $instances, EnforcementStates $states): void
    {
        $end = microtime(true) + self::SECONDS;
        // zuerst, was am längsten nicht gefragt wurde: So kommt auch bei langsamen Modulen jedes dran
        foreach ($instances->sortBy(fn (ModuleInstance $i): string => (string) $i->passkey_tried_at?->format('Y-m-d H:i:s')) as $instance) {
            if (microtime(true) >= $end) {
                return;
            }
            $states->refresh($instance);
        }
    }

    private static function time(?Carbon $at): ?string
    {
        return $at?->copy()->setTimezone(PortalDates::ZONE)->format('d.m.Y H:i');
    }
}
