<?php

namespace Tests\Support;

use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Testing\FakeIdent;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/** Portal eingeschaltet, Schule A freigeschaltet, zwei Admin-Personen und ein nachgestellter Anmeldedienst. Nur erfundene Daten. */
trait PortalFixtures
{
    use RoleFixtures {
        setUp as setUpRoles;
    }

    private FakeIdent $ident;

    private Account $anna;

    private Account $beat;

    protected function setUp(): void
    {
        // Der Provider liest den Schalter beim Start
        putenv('IDENT_PORTAL_ENABLED=true');
        $_ENV['IDENT_PORTAL_ENABLED'] = $_SERVER['IDENT_PORTAL_ENABLED'] = 'true';
        try {
            $this->setUpRoles();
        } finally {
            putenv('IDENT_PORTAL_ENABLED');
            unset($_ENV['IDENT_PORTAL_ENABLED'], $_SERVER['IDENT_PORTAL_ENABLED']);
        }
        $this->withoutVite();
        config(['ident.portal.client_id' => 'client-portal', 'inertia.testing.ensure_pages_exist' => is_dir(resource_path('js/pages'))]);
        $this->ident = FakeIdent::install('ident', 'portal', 'client-portal');
        config(['ident.issuer' => FakeIdent::ISSUER]);
        $this->schuleA->update(['portal_enabled_at' => now(), 'privacy_notice_url' => 'https://schule-a.example/datenschutz', 'privacy_notice_version' => '2026-12']);
        $this->anna = $this->staff('anna', 'Anna Admin', $this->schuleA);
        $this->beat = $this->staff('beat', 'Beat Beispiel', $this->schuleA);
        $this->install($this->anna);
        $this->install($this->beat);
    }

    private function staff(string $subject, ?string $name, Organization ...$organizations): Account
    {
        $account = $this->person($subject, ...$organizations);
        $account->update(['issuer' => FakeIdent::ISSUER, 'display_name' => $name, 'email' => "{$subject}@schule.example"]);

        return $account;
    }

    /** Wirksame Zuweisung ohne den Weg über eine zweite Person. */
    private function install(Account $account, string $role = 'org_admin', ?Organization $organization = null): RoleAssignment
    {
        $organization ??= $this->schuleA;
        $assignment = new RoleAssignment;
        $assignment->forceFill(['organization_id' => $organization->id, 'account_id' => $account->id, 'function_role' => $role, 'scopes' => ['organization' => (string) $organization->id],
            'state' => RoleAssignment::ACTIVE, 'valid_from' => new DateTimeImmutable('-1 day'), 'requested_by' => $account->id, 'approved_by' => null, 'order_reference' => 'SCH-2026-1', 'operator' => 'test-op'])->save();
        if ($role === 'org_admin') {
            Membership::query()->where('account_id', $account->id)->where('organization_id', $organization->id)->update(['org_role' => 'admin']);
        }

        return $assignment;
    }

    /** Anmelden über den nachgestellten Dienst; ohne `$passkey` nur mit Passwort. */
    private function login(string $subject, bool $passkey = true): TestResponse
    {
        $this->ident->subject = $subject;
        $this->ident->amr = $passkey ? ['user', 'mfa'] : ['pwd'];
        $start = $this->get('/portal/anmelden/start')->assertRedirect();

        return $this->get($this->ident->authorize((string) $start->headers->get('Location')));
    }

    private function signIn(Account $account, ?Organization $organization = null): void
    {
        $this->flushSession();
        $this->login((string) $account->subject)->assertRedirect(route('portal.home'));
        $this->post('/portal/schule-waehlen', ['organization' => ($organization ?? $this->schuleA)->id])->assertRedirect(route('portal.school'));
    }

    /**
     * @param  callable(AssertableInertia): mixed|null  $check
     * @param  array<string, string>|null  $search  Suche: POST statt GET
     */
    private function page(string $url, string $component, ?callable $check = null, ?array $search = null): TestResponse
    {
        return ($search === null ? $this->get($url) : $this->post($url, $search))->assertOk()->assertInertia(function (AssertableInertia $page) use ($component, $check): void {
            $page->component($component);
            if ($check !== null) {
                $check($page);
            }
        });
    }

    /** Zweck und Geschäftsnummer nennen, sonst zeigt das Protokoll der Schule nichts (#243). */
    private function readAudit(): void
    {
        $this->post('/portal/schule/protokoll/zweck', ['purpose' => 'incident', 'case' => 'ISV-2027-0042'])->assertRedirect(route('portal.audit'));
    }

    private function operators(string $value): void
    {
        config(['ident.portal.operators' => $value]);
    }

    private function audited(string $action, string $result = 'ok'): bool
    {
        return DB::table('security_events')->where('action', $action)->where(fn ($q) => $result === 'ok' ? $q->whereNull('result')->orWhere('result', 'ok') : $q->where('result', $result))->exists();
    }
}
