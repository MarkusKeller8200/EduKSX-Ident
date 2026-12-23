<?php

namespace App\Http\Controllers\Portal;

use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\FirstAdminRequest;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use App\Models\Organization;
use App\Models\PlatformAssignment;
use App\Models\PortalOperator;
use App\Models\RoleAssignment;
use App\Portal\OperatorAccess;
use App\Portal\PortalDates;
use App\Portal\PortalRights;
use App\Providers\PortalServiceProvider;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Settings\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Betreiberbereich (#188): Übersicht, Konto nachschlagen, Angaben zur Betreiberin. */
final class OperatorController extends PortalController
{
    public function overview(): Response
    {
        $platform = PlatformAssignment::query()->with('module')->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE])->get();
        $withAdmin = RoleAssignment::query()->where('function_role', 'org_admin')->where('state', RoleAssignment::ACTIVE)->where('valid_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))->select('organization_id');

        return Inertia::render('operator/overview', ['counts' => [
            'organizations' => Organization::query()->count(),
            'enabled' => Organization::query()->whereNotNull('portal_enabled_at')->count(),
            'without_admin' => Organization::query()->whereNotIn('id', $withAdmin)->count(),
            'first_admin' => FirstAdminRequest::query()->where('state', FirstAdminRequest::OPEN)->where('expires_at', '>', now())->count(),
            'manifests' => ModuleAccessManifest::query()->whereNull('approved_at')->whereIn('module_id', ConnectedModule::query()->active()->select('id'))->distinct()->count('module_id'),
            'platform_requests' => $platform->where('state', RoleAssignment::REQUESTED)->count(),
            'operator_requests' => PortalOperator::query()->where('state', PortalOperator::REQUESTED)->where('created_at', '>=', OperatorAccess::limit())->count(),
            'platform_reviews' => $platform->filter(fn (PlatformAssignment $a): bool => $a->state === RoleAssignment::ACTIVE && self::reviewSoon($a))->count(),
        ], 'code' => $this->context->operatorCode()]);
    }

    /** Fällig ab 30 Tagen vor dem Termin. */
    public static function reviewSoon(PlatformAssignment $a): bool
    {
        $due = PlatformAssignments::reviewDue($a);

        return $due !== null && $due < now()->addDays(30);
    }

    /** Konto über die genaue Adresse oder ID; keine Suche über Teile und Namen. Jeder Aufruf steht im Protokoll. */
    public function accounts(Request $request): Response
    {
        $search = $request->isMethod('post') ? trim((string) ($request->validate(['konto' => ['nullable', 'string', 'max:254']])['konto'] ?? '')) : '';
        $found = [];
        if ($search !== '') {
            $accounts = Str::isUuid($search) ? Account::query()->whereKey(strtolower($search))->get()
                : (str_contains($search, '@') ? Account::query()->whereRaw('lower(email) = ?', [mb_strtolower($search)])->limit(10)->get() : collect());
            foreach ($accounts as $account) {
                $found[] = ['id' => $account->id, 'name' => self::name($account), 'login' => self::login($account), 'linked' => $account->subject !== null, 'locked' => PortalRights::locked($account),
                    'memberships' => Membership::query()->where('account_id', $account->id)->with('organization')->get()
                        ->map(fn (Membership $m): array => ['organization' => $m->organization?->name, 'status' => $m->status, 'since' => PortalDates::show($m->since())])->all()];
            }
            $this->context->record('account.viewed', count($found) === 1 ? ['type' => 'account', 'id' => (string) $found[0]['id']] : null, ['count' => count($found)]);
        }

        return Inertia::render('operator/accounts', ['search' => $search, 'found' => $found]);
    }

    public function settings(Settings $settings): Response
    {
        return Inertia::render('operator/settings', ['fields' => array_map(fn (string $key, array $d): array => ['key' => substr($key, 7), 'label' => $d['label'], 'type' => $d['type'], 'value' => $settings->string($key)],
            array_keys(PortalServiceProvider::SETTINGS), PortalServiceProvider::SETTINGS)]);
    }

    public function saveSettings(Request $request, Settings $settings): RedirectResponse
    {
        $keys = array_map(fn (string $key): string => substr($key, 7), array_keys(PortalServiceProvider::SETTINGS));
        $data = $request->validate(array_fill_keys($keys, ['nullable', 'string', 'max:300']));

        return $this->attempt('settings', function () use ($data, $keys, $settings): string {
            $values = [];
            foreach ($keys as $key) {
                $values["portal.{$key}"] = trim((string) ($data[$key] ?? ''));
            }
            if ($values['portal.privacy_url'] !== '' && ! str_starts_with($values['portal.privacy_url'], 'https://')) {
                throw new ProblemException(422, 'invalid_setting', 'Die Adresse der Datenschutzerklärung muss mit https:// beginnen.');
            }
            try {
                $changed = $settings->set($values, (string) $this->context->account()->id);
            } catch (InvalidArgumentException $e) {
                throw new ProblemException(422, 'invalid_setting', $e->getMessage());
            }
            $this->context->record('settings.changed', null, ['keys' => $changed]);

            return $changed === [] ? 'Es war nichts zu ändern.' : 'Angaben gespeichert.';
        });
    }

    /** Konto, das die Betreiberperson nennt: genaue ID oder eindeutige Adresse. */
    public static function account(string $value): Account
    {
        $value = trim($value);
        $found = Str::isUuid($value) ? Account::query()->whereKey(strtolower($value))->get() : (str_contains($value, '@') ? Account::query()->whereRaw('lower(email) = ?', [mb_strtolower($value)])->limit(2)->get() : collect());
        if ($found->count() > 1) {
            throw new ProblemException(422, 'ambiguous_account', 'Zu dieser Adresse gibt es mehrere Konten. Bitte die Konto-ID angeben.');
        }

        return $found->first() ?? throw new ProblemException(422, 'unknown_account', 'Zu dieser Angabe gibt es kein Konto.');
    }

    /** @return list<string> Prüfregel für die Referenz des Auftrags */
    public static function order(): array
    {
        return ['required', 'string', 'max:100', 'regex:'.RoleAssignments::REFERENCE];
    }

    /** @var array<string, string> */
    public const ORDER_MESSAGES = ['order.required' => 'Bitte die Referenz des Auftrags angeben.', 'order.regex' => 'Nur eine Referenz ohne Leerzeichen, z. B. A-2026-14. Keine Namen und Gründe.'];
}
