<?php

namespace Tests\Feature;

use App\Instances\ModuleInstances;
use App\Instances\OperatorActor;
use App\Models\AccessConfiguration;
use App\Models\AccessProposal;
use App\Models\ConnectedModule;
use App\Models\Invitation;
use App\Models\LoginServiceClient;
use App\Models\Membership;
use App\Models\MembershipRemoval;
use App\Models\ModuleAssignment;
use App\Models\ModuleInstance;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use App\Models\Transition;
use App\Models\TransitionClaim;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

/**
 * Angriffstests je Route (#245, KONZEPT-API-GUIDELINE C10 Nr. 5): ohne Anmeldung, mit fremder Kennung, mit zu tiefer Rolle.
 *
 * Die Routen kommen aus der Anwendung. Eine neue Route ohne Eintrag in {@see MATRIX} lässt den Test scheitern, ebenso ein Eintrag
 * ohne Route. Öffentliche Routen sind einzeln begründet. Nur erfundene Daten.
 */
final class RouteMatrixTest extends TestCase
{
    use PortalFixtures, RefreshDatabase {
        PortalFixtures::setUp as private fixtures;
    }

    private const T = '7b0c1f2e-0000-4000-8000-000000000001';

    private const ID = '7b0c1f2e-0000-4000-8000-0000000000ff';

    /**
     * Art je Route:
     * - `public`: ohne Anmeldung erreichbar, mit Begründung
     * - `signed`: nur mit Signatur des Anmeldedienstes
     * - `token`: Zugriffstoken einer Person (fremde Schule und fremdes Konto: {@see MeModulesTest})
     * - `service`: Dienst-Token einer Instanz mit genau diesem Scope
     * - `person`: angemeldete Person, nur eigene Angaben
     * - `school`: gewählte Schule, Passkey und eines dieser Rechte; ohne Angabe prüft der Dienst das Recht je Aktion
     * - `operator`: Betreiberperson mit Passkey
     *
     * @var array<string, list<string>>
     */
    private const MATRIX = [
        'GET /' => ['public', 'Startseite mit Links, ohne Daten und ohne Sitzung (#112)'],
        'GET .well-known/eduksx-module.json' => ['public', 'Steckbrief des Moduls, für andere Module bestimmt (Plattform S5)'],
        'GET health' => ['public', 'Betriebszustand ohne Personendaten (Plattform S8)'],
        'GET metrics' => ['public', 'verlangt selbst ein Token des Betriebs, ohne Token 401, 403 oder 404'],
        'GET up' => ['public', 'Lebenszeichen für den Container, ohne Angaben'],
        'GET bestaetigung' => ['public', 'leeres Formular; Schlüssel und Code kennt nur die bestätigende Stelle (E54)'],
        'POST bestaetigung' => ['public', 'Schlüssel und Einmalcode, mengenbegrenzt, immer dieselbe Meldung (E54)'],
        'POST bestaetigung/entscheid' => ['public', 'nur mit verschlüsseltem Verweis aus dem vorherigen Schritt (E54)'],
        'GET rollen/anmeldung' => ['public', 'Rücksprung der Anmeldung, nur mit eigenem Cookie gültig (VM7)'],
        'GET rollen/{step}' => ['public', 'leitet ohne Anmeldung zum Anmeldedienst weiter (VM7)'],
        'POST rollen/{step}' => ['public', 'nur mit Cookie der frischen Anmeldung (VM7)'],
        'GET portal/anmelden' => ['public', 'Anmeldeseite'],
        'GET portal/anmelden/start' => ['public', 'leitet zum Anmeldedienst weiter'],
        'GET portal/anmelden/rueckkehr' => ['public', 'Rücksprung der Anmeldung, prüft Zustand und Token'],
        'POST portal/abmelden' => ['public', 'beendet nur die eigene Sitzung'],
        'GET portal/sitemap' => ['public', 'nennt nur, was die Person öffnen darf'],
        'GET portal/info/{seite}' => ['public', 'Pflichtseiten (Impressum, Datenschutz, Barrierefreiheit)'],
        'GET portal/einladung' => ['public', 'leere Seite; der Schlüssel steht hinter «#» (EL3)'],
        'POST portal/einladung' => ['public', 'Schlüssel aus dem Link, mengenbegrenzt, immer dieselbe Meldung (EL4)'],
        'POST portal/einladung/annehmen' => ['public', 'nur mit eingelöstem Link und Anmeldung in der Sitzung (EL5)'],
        'POST portal/einladung/spaeter' => ['public', 'vergisst nur die eigene Sitzung'],
        'POST portal/einladung/ablehnen' => ['public', 'nur mit eingelöstem Link in der Sitzung (EL4)'],
        'GET portal/uebertritt/bestaetigen' => ['public', 'merkt nur die Kennung und verlangt dann die Anmeldung (UT14)'],
        'GET portal/uebertritt/einloesen' => ['public', 'leere Seite; der Code steht hinter «#» (UT14)'],
        'GET portal/uebernahme' => ['public', 'merkt nur die Kennung und verlangt dann die Anmeldung (UE2)'],

        'POST api/v1/zitadel/claims' => ['signed'],
        'POST api/v1/zitadel/edulog-intent' => ['signed'],
        'POST api/v1/zitadel/events' => ['signed'],
        'GET api/v1/me/modules' => ['token'],

        'GET api/v1/access/assignments/{assignment}' => ['service', 'ident:access.assignments'],
        'GET api/v1/access/state' => ['service', 'ident:access.state'],
        'POST api/v1/access/staffing' => ['service', 'ident:access.staffing'],
        'POST api/v1/access/proposals' => ['service', 'ident:access.proposals'],
        'POST api/v1/access/module-roles/people' => ['service', 'ident:access.module_roles'],
        'POST api/v1/access/module-roles/steps' => ['service', 'ident:access.module_roles'],
        'GET api/v1/access/module-roles/steps/{step}' => ['service', 'ident:access.module_roles'],
        'POST api/v1/accounts/status' => ['service', 'ident:accounts.status'],
        'PUT api/v1/transitions/{transition}' => ['service', 'ident:transitions.report'],
        'GET api/v1/transitions/{transition}' => ['service', 'ident:transitions.report'],
        'POST api/v1/transitions/{transition}/claims' => ['service', 'ident:transitions.assign'],
        'GET api/v1/transitions/{transition}/claims' => ['service', 'ident:transitions.assign'],
        'DELETE api/v1/transitions/{transition}/claims/{claim}' => ['service', 'ident:transitions.assign'],
        'POST api/v1/transitions/{transition}/assignments' => ['service', 'ident:transitions.assign'],
        'GET api/v1/transitions/{transition}/assignments' => ['service', 'ident:transitions.assign'],
        'DELETE api/v1/transitions/{transition}/assignments/{assignment}' => ['service', 'ident:transitions.assign'],

        'GET api/v1/transition-organizations' => ['service', 'ident:transitions.organizations'],

        'GET portal' => ['person'],
        'GET portal/bestaetigen' => ['person'],
        'POST portal/schule-waehlen' => ['person'],
        'POST portal/uebernahme' => ['person'],
        'POST portal/uebernahme/abbrechen' => ['person'],
        'POST portal/uebertritt/bestaetigen' => ['person'],
        'POST portal/uebertritt/abbrechen' => ['person'],
        'POST portal/uebertritt/einloesen' => ['person'],
        'POST portal/uebertritt/vorschlaege/{claim}/zurueckziehen' => ['person'],

        'GET portal/schule' => ['school'],
        'GET portal/schule/antraege' => ['school', AccessAdministration::APPROVALS_REVIEW],
        'GET portal/schule/austritte' => ['school', AccessAdministration::ASSIGNMENTS_REVOKE],
        'POST portal/schule/austritte' => ['school', AccessAdministration::ASSIGNMENTS_REVOKE],
        'POST portal/schule/austritte/entziehen' => ['school', AccessAdministration::ASSIGNMENTS_REVOKE],
        'POST portal/schule/austritte/{removal}/{action}' => ['school', AccessAdministration::ASSIGNMENTS_REVOKE],
        'GET portal/schule/betrieb' => ['school', AccessAdministration::ASSIGNMENTS_READ],
        'GET portal/schule/einladungen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/einladungen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/einladungen/{invitation}/zurueckziehen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'GET portal/schule/import' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/import' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'GET portal/schule/module' => ['school', AccessAdministration::MAPPINGS_READ],
        'GET portal/schule/module/{module}' => ['school', AccessAdministration::MAPPINGS_READ],
        'POST portal/schule/module/{module}' => ['school', AccessAdministration::MAPPINGS_UPDATE],
        'GET portal/schule/modulrollen' => ['school', AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::APPROVALS_REVIEW],
        'POST portal/schule/modulrollen/{kind}/{id}/{action}' => ['school', AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::APPROVALS_REVIEW],
        'POST portal/schule/modulrollen/{module}/sichten' => ['school', AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::APPROVALS_REVIEW],
        'GET portal/schule/passkey-pflicht' => ['school', AccessAdministration::MAPPINGS_READ],
        'POST portal/schule/passkey-pflicht/lesen' => ['school', AccessAdministration::ROLES_UPDATE],
        'GET portal/schule/personen' => ['school', AccessAdministration::ASSIGNMENTS_READ],
        'POST portal/schule/personen' => ['school', AccessAdministration::ASSIGNMENTS_READ],
        'GET portal/schule/personen/{membership}' => ['school', AccessAdministration::ASSIGNMENTS_READ],
        'POST portal/schule/personen/{membership}/ablehnen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/personen/{membership}/bestaetigen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/personen/{membership}/entziehen' => ['school', AccessAdministration::ASSIGNMENTS_REVOKE],
        'POST portal/schule/personen/{membership}/verlaengern' => ['school', AccessAdministration::REVIEWS_MANAGE],
        'POST portal/schule/personen/{membership}/rollen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'GET portal/schule/protokoll' => ['school', AccessAdministration::AUDIT_READ],
        'POST portal/schule/protokoll/zweck' => ['school', AccessAdministration::AUDIT_READ],
        'GET portal/schule/rollen' => ['school', AccessAdministration::ROLES_READ],
        'POST portal/schule/rollen' => ['school', AccessAdministration::ROLES_CREATE],
        'GET portal/schule/rollen/import' => ['school', AccessAdministration::ROLES_CREATE],
        'POST portal/schule/rollen/import' => ['school', AccessAdministration::ROLES_CREATE],
        'POST portal/schule/rollen/{role}/archivieren' => ['school', AccessAdministration::ROLES_ARCHIVE],
        'POST portal/schule/rollen/{role}/umbenennen' => ['school', AccessAdministration::ROLES_UPDATE],
        'GET portal/schule/ueberpruefung' => ['school', AccessAdministration::REVIEWS_MANAGE],
        'GET portal/schule/uebertritt-liste' => ['school', AccessAdministration::ROLES_UPDATE],
        'POST portal/schule/uebertritt-liste' => ['school', AccessAdministration::ROLES_UPDATE],
        'GET portal/schule/vorschlaege' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/vorschlaege/{proposal}/ablehnen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'POST portal/schule/vorschlaege/{proposal}/bestaetigen' => ['school', AccessAdministration::ASSIGNMENTS_CREATE],
        'GET portal/schule/zuordnungen/{configuration}' => ['school', AccessAdministration::MAPPINGS_READ, AccessAdministration::APPROVALS_REVIEW],
        'POST portal/schule/zuordnungen/{configuration}/{action}' => ['school'],
        'POST portal/schule/zuweisungen/{assignment}/{action}' => ['school'],

        'GET portal/betrieb' => ['operator'],
        'GET portal/betrieb/angaben' => ['operator'],
        'POST portal/betrieb/angaben' => ['operator'],
        'GET portal/betrieb/betreiberpersonen' => ['operator'],
        'POST portal/betrieb/betreiberpersonen' => ['operator'],
        'POST portal/betrieb/betreiberpersonen/{entry}/{action}' => ['operator'],
        'GET portal/betrieb/konten' => ['operator'],
        'POST portal/betrieb/konten' => ['operator'],
        'GET portal/betrieb/module' => ['operator'],
        'POST portal/betrieb/module' => ['operator'],
        'GET portal/betrieb/module/{module}' => ['operator'],
        'POST portal/betrieb/module/{module}/auffrischen' => ['operator'],
        'POST portal/betrieb/module/{module}/berechtigungen/{action}' => ['operator'],
        'POST portal/betrieb/module/{module}/zustand' => ['operator'],
        'GET portal/betrieb/plattformrollen' => ['operator'],
        'POST portal/betrieb/plattformrollen' => ['operator'],
        'POST portal/betrieb/plattformrollen/{assignment}/{action}' => ['operator'],
        'GET portal/betrieb/schulen' => ['operator'],
        'POST portal/betrieb/schulen' => ['operator'],
        'GET portal/betrieb/schulen/{organization}' => ['operator'],
        'POST portal/betrieb/schulen/{organization}' => ['operator'],
        'GET portal/betrieb/schulen/{organization}/erste-admin-person' => ['operator'],
        'POST portal/betrieb/schulen/{organization}/erste-admin-person' => ['operator'],
        'POST portal/betrieb/schulen/{organization}/portal' => ['operator'],
        'POST portal/betrieb/schulen/{organization}/schreibweisen' => ['operator'],
        'POST portal/betrieb/schulen/{organization}/schreibweisen/{alias}/entfernen' => ['operator'],
    ];

    /** Funktionsrollen mit Rechten der Rechteverwaltung, aus denen der Test je Route eine ohne das nötige Recht wählt. */
    private const ROLES = ['board.president', 'governance.security_officer', 'governance.auditor', 'ict.application_manager', 'governance.data_owner', 'org_admin'];

    protected function setUp(): void
    {
        $this->fixtures();
        config(['ident.transitions.enabled' => true, 'ident.access_proposals.enabled' => true, 'ident.module_roles.enabled' => true, 'ident.accounts_status.enabled' => true,
            'ident.module_roles.client_id' => 'bestaetigung', 'ident.portal.per_minute' => 1000, 'app.url' => 'https://ident.example', 'ident.portal.operators' => "op-b:{$this->beat->id}"]);
        LoginServiceClient::query()->create(['client_id' => 'bestaetigung', 'label' => 'Bestätigung', 'purpose' => 'Rollen im Modul bestätigen', 'state' => LoginServiceClient::ACTIVE, 'order_reference' => 'SCH-2027-1', 'operator' => 'test-op']);
    }

    /** Brauchen ein Steckbrief-Modul mit Freigabe der Schule; fremde Schule mit Gegenprobe: ModuleRoleStepTest; das Beenden einer Zuweisung: TransitionHandoverTest */
    private const NO_COUNTER_CHECK = ['POST api/v1/access/module-roles/people', 'POST api/v1/access/module-roles/steps', 'GET api/v1/access/module-roles/steps/{step}',
        'DELETE api/v1/transitions/{transition}/assignments/{assignment}'];

    public function test_every_route_is_in_the_matrix(): void
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $routes[] = self::key($route);
        }
        $this->assertSame([], array_values(array_diff($routes, array_keys(self::MATRIX))), 'Neue Route: in MATRIX eintragen und einstufen, öffentliche begründen');
        $this->assertSame([], array_values(array_diff(array_keys(self::MATRIX), $routes)), 'Eintrag ohne Route');
        foreach (self::MATRIX as $key => $entry) {
            $this->assertTrue($entry[0] !== 'public' || mb_strlen($entry[1] ?? '') >= 10, "{$key}: Begründung fehlt");
        }
    }

    /** @param  list<string>  $entry */
    #[DataProvider('routes')]
    public function test_without_sign_in(string $key, array $entry): void
    {
        $response = $this->send($key, ['accept' => 'text/html']);
        match ($entry[0]) {
            'public' => $this->assertContains($response->getStatusCode(), [200, 302, 303, 401, 403, 404, 422, 503], $key),
            'person', 'school', 'operator' => $response->assertRedirect(route('portal.login')),
            default => $response->assertUnauthorized(),
        };
        if ($entry[0] === 'public') {
            foreach (['anna', 'beat', 'Anna Admin', 'schule.example', (string) $this->schuleA->id, $this->schuleA->name] as $value) {
                $this->assertStringNotContainsStringIgnoringCase($value, (string) $response->getContent(), "{$key} verrät Angaben");
            }
        }
    }

    /** @param  list<string>  $entry */
    #[DataProvider('routes')]
    public function test_with_too_low_a_role(string $key, array $entry): void
    {
        if ($entry[0] === 'service') {
            $other = $entry[1] === 'ident:access.state' ? 'ident:access.assignments' : 'ident:access.state';
            $this->send($key, ['token' => $this->issue($other, $this->schuleA)])->assertForbidden();

            return;
        }
        if ($entry[0] === 'operator') {
            $this->signIn($this->anna);   // Admin-Person einer Schule
            $this->send($key)->assertForbidden();

            return;
        }
        if ($entry[0] !== 'school') {
            $this->assertContains($entry[0], ['public', 'signed', 'token', 'person']);   // keine Stufen; fremde Angaben prüft test_with_a_foreign_id

            return;
        }
        // ohne Rolle: die Schule lässt sich gar nicht wählen
        $this->login((string) $this->staff('lena', 'Lena Lehrperson', $this->schuleA)->subject);
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id]);
        $this->send($key)->assertRedirect(route('portal.home'));
        // nur mit Passwort: keine Verwaltung, auch nicht als Admin-Person
        $this->flushSession();
        $this->login('anna', false);
        $this->post('/portal/schule-waehlen', ['organization' => $this->schuleA->id]);
        $this->send($key)->assertRedirect(route('portal.home'));

        $rights = array_slice($entry, 1);
        if ($rights === []) {
            return;   // je Aktion ein anderes Recht: test_actions_without_the_right
        }
        $role = array_values(array_filter(self::ROLES, fn (string $role): bool => array_intersect($rights, AccessAdministration::rights($role)) === []))[0] ?? null;
        if ($role === null) {
            // jede Rolle der Rechteverwaltung darf hier lesen; die Stufe darunter (ohne Rolle) ist oben geprüft
            $this->assertSame('GET portal/schule/zuordnungen/{configuration}', $key, 'Keine Rolle ohne dieses Recht: ROLES ergänzen');

            return;
        }
        $low = $this->staff('tief', 'Tina Tief', $this->schuleA);
        $this->install($low, $role);
        $this->signIn($low);
        $this->send($key)->assertForbidden();
    }

    /** @param  list<string>  $entry */
    #[DataProvider('routes')]
    public function test_with_a_foreign_id(string $key, array $entry): void
    {
        if ($entry[0] === 'service') {
            Transition::query()->create(['id' => self::T, 'organization_id' => $this->schuleB->id, 'school_year' => now()->year + 1, 'state' => 'open', 'sequence' => 1,
                'sending_organizations' => [self::ID], 'classes' => [], 'single_cases' => []]);
            $rows = $this->foreign();
            unset($rows['claim']);   // die Adresse nennt hier die Kennung der Registry, nicht den Datensatz
            TransitionClaim::query()->update(['state' => TransitionClaim::OPEN, 'account_id' => null]);
            $this->schuleB->forceFill(['portal_enabled_at' => now()])->save();
            DB::table('access_proposal_openings')->insert(['id' => self::ID, 'organization_id' => $this->schuleB->id, 'module_id' => $this->glossary->id, 'order_reference' => 'SCH-2027-1', 'operator' => 'test-op']);
            $foreign = $this->send($key, ['token' => $this->issue($entry[1], $this->schuleA), 'organization' => $this->schuleB, 'rows' => $rows]);
            if ($key === 'POST api/v1/accounts/status') {
                // beantwortet jede Kennung; an einer fremden Schule ist auch ein bestätigtes Mitglied «nicht (mehr) da»
                $this->assertSame([['subject' => 'beat', 'organization_id' => (string) $this->schuleB->id, 'status' => 'removed']], $foreign->assertOk()->json('accounts'));

                return;
            }
            if ($key === 'GET api/v1/transition-organizations') {
                // nimmt keine Kennung an: Eine Schule ohne Zustimmung steht nicht in der Liste (#244)
                $this->assertSame([(string) $this->schuleA->id, []], [$foreign->assertOk()->json('organization_id'), $foreign->json('organizations')]);

                return;
            }
            $foreign->assertNotFound();
            $this->assertStringNotContainsString($this->schuleB->name, (string) $foreign->getContent());
            // Gegenprobe: Mit dem Schlüssel der eigenen Schule findet dieselbe Anfrage etwas; sonst bewiese die Abweisung oben nichts
            if (! in_array($key, self::NO_COUNTER_CHECK, true)) {
                $own = $this->send($key, ['token' => $this->issue($entry[1], $this->schuleB, 'eigene'), 'organization' => $this->schuleB, 'rows' => $rows]);
                $this->assertNotContains($own->getStatusCode(), [401, 403, 404, 500], "{$key}: ".$own->getContent());
            }

            return;
        }
        if (! in_array($entry[0], ['school', 'person'], true)) {
            $this->assertContains($entry[0], ['public', 'signed', 'token', 'operator']);   // Betrieb sieht alle Schulen; die übrigen nehmen keine Kennung einer Schule

            return;
        }
        $rows = $this->foreign();
        foreach (['governance.data_owner', 'governance.auditor'] as $role) {
            $this->install($this->anna, $role);
        }
        $this->signIn($this->anna);
        $before = array_map(fn (object $row): array => $row->refresh()->getAttributes(), $rows);
        $name = preg_match('/\{(membership|assignment|configuration|invitation|proposal|removal|id|role|claim)\}/', $key, $m) === 1 ? $m[1] : null;
        $response = $this->send($key, ['rows' => $rows, 'organization' => $this->schuleB]);
        if ($name === 'claim' || $key === 'POST portal/schule-waehlen') {
            $response->assertRedirect()->assertSessionHas('error');
        } elseif ($name !== null) {
            $response->assertNotFound();
        } else {
            $this->assertLessThan(500, $response->getStatusCode(), $key);
        }
        $this->assertStringNotContainsString($this->schuleB->name, (string) $response->getContent(), $key);
        $this->assertSame($before, array_map(fn (object $row): array => $row->refresh()->getAttributes(), $rows), "{$key} ändert fremde Daten");
    }

    /** Der ZAP-Lauf beginnt nur, wenn das Ziel diese Seite zeigt (#245); sonst bestünde er auch gegen eine Wartungsseite. */
    public function test_the_scan_recognises_the_login_page(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/zap.yml'));
        $this->assertSame(1, preg_match("/grep -qE '([^']+)'/", $workflow, $m));
        $this->assertMatchesRegularExpression('~'.$m[1].'~', (string) $this->get('/portal/anmelden')->assertOk()->getContent());
    }

    /** Aktionen mit eigener Prüfung des Rechts: Wer nur lesen darf, ändert nichts. */
    public function test_actions_without_the_right(): void
    {
        $auditor = $this->staff('nora', 'Nora Nurlesen', $this->schuleA);
        $this->install($auditor, 'governance.auditor');
        $rows = $this->foreign($this->schuleA);
        $this->signIn($auditor);
        foreach (['approve', 'reject', 'suspend', 'resume', 'revoke', 'review'] as $action) {
            $this->post("/portal/schule/zuweisungen/{$rows['assignment']->getKey()}/{$action}")->assertRedirect()->assertSessionHas('error');
        }
        foreach (['submit', 'publish', 'discard', 'approve', 'reject'] as $action) {
            $this->post("/portal/schule/zuordnungen/{$rows['configuration']->getKey()}/{$action}")->assertRedirect()->assertSessionHas('error');
        }
        $this->assertSame([RoleAssignment::ACTIVE, 'draft'], [$rows['assignment']->refresh()->getAttribute('state'), $rows['configuration']->refresh()->getAttribute('state')]);
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function routes(): array
    {
        return array_combine(array_keys(self::MATRIX), array_map(fn (string $key): array => [$key, self::MATRIX[$key]], array_keys(self::MATRIX)));
    }

    private static function key(RoutingRoute $route): string
    {
        return array_values(array_diff($route->methods(), ['HEAD']))[0].' '.($route->uri() === '/' ? '/' : ltrim($route->uri(), '/'));
    }

    private function issue(string $scope, Organization $organization, string $name = 'matrix'): string
    {
        $registry = str_starts_with($scope, 'ident:transitions.');
        if ($registry && ConnectedModule::query()->where('module_key', 'registry')->doesntExist()) {
            $this->connectModule('registry', ['sender']);
        }
        $this->artisan('ident:instance', ['action' => 'add', 'instance' => $name, '--module' => $registry ? 'registry' : 'glossary', '--operator' => 'test-op',
            '--scope' => [$scope], '--organization' => [$organization->name]])->assertSuccessful();

        return app(ModuleInstances::class)->issueToken(new OperatorActor('test-op'), ModuleInstance::query()->where('name', $name)->sole(), 'test')['plain'];
    }

    /**
     * Ein Datensatz je Kennung in einer Adresse.
     *
     * @return array<string, Membership|RoleAssignment|AccessConfiguration|Invitation|AccessProposal|ModuleAssignment|RoleSuspension|OrganizationRole|TransitionClaim>
     */
    private function foreign(?Organization $organization = null): array
    {
        $organization ??= $this->schuleB;
        $person = $this->staff('fremd', 'Franz Fremd', $organization);
        $at = ['organization_id' => $organization->id, 'account_id' => $person->id];
        $module = ['module_id' => $this->glossary->id];
        if (! Transition::query()->whereKey(self::T)->exists()) {
            Transition::query()->create(['id' => self::T, 'organization_id' => $organization->id, 'school_year' => now()->year + 1, 'state' => 'open', 'sequence' => 1,
                'sending_organizations' => [self::ID], 'classes' => [], 'single_cases' => []]);
        }
        $make = function (string $model, array $values) {
            $row = new $model;
            $row->forceFill($values)->save();

            return $row;
        };

        return [
            'membership' => Membership::query()->where('account_id', $person->id)->sole(),
            'assignment' => $this->install($person, 'pedagogy.teacher', $organization),
            'configuration' => $make(AccessConfiguration::class, ['organization_id' => $organization->id, ...$module, 'version' => 1, 'base_version' => 0, 'state' => 'draft', 'content' => [], 'released' => [],
                'requested_by' => $person->id, 'order_reference' => 'SCH-2027-1', 'operator' => 'test-op']),
            'invitation' => $make(Invitation::class, ['organization_id' => $organization->id, 'email' => 'neu@schule.example', 'email_hash' => str_repeat('a', 64), 'token_hash' => str_repeat('b', 64),
                'state' => Invitation::OPEN, 'notice_version' => '2026-12', 'expires_at' => now()->addDay()]),
            'removal' => $make(MembershipRemoval::class, ['organization_id' => $organization->id, 'state' => MembershipRemoval::REQUESTED, 'membership_ids' => [], 'people' => 6]),
            'proposal' => $make(AccessProposal::class, [...$at, ...$module, 'role' => 'reader', 'state' => AccessProposal::OPEN, 'expires_at' => now()->addDay()]),
            'zuweisung' => $make(ModuleAssignment::class, [...$at, ...$module, 'role' => 'reader', 'state' => 'requested', 'token_id' => self::ID, 'valid_until' => now()->addMonth()]),
            'role' => $make(OrganizationRole::class, ['organization_id' => $organization->id, 'role_key' => 'org.fremde-rolle', 'parent' => 'pedagogy.teacher', 'name' => 'Fremde Rolle', 'order_reference' => 'SCH-2027-1', 'operator' => 'test-op']),
            'claim' => $make(TransitionClaim::class, ['transition_id' => self::T, 'claim_id' => self::ID, 'state' => TransitionClaim::REDEEMED, 'account_id' => $person->id, 'claim_hash' => str_repeat('c', 64), 'expires_at' => now()->addDay()]),
        ];
    }

    /** @param  array{token?: string, accept?: string, organization?: Organization, rows?: array<string, mixed>}  $with */
    private function send(string $key, array $with = []): TestResponse
    {
        [$method, $uri] = explode(' ', $key, 2);
        $rows = $with['rows'] ?? [];
        $organization = (string) ($with['organization'] ?? $this->schuleA)->id;
        $values = ['transition' => self::T, 'step' => self::ID, 'seite' => 'impressum', 'module' => 'glossary', 'kind' => 'zuweisung', 'id' => isset($rows['zuweisung']) ? $rows['zuweisung']->getKey() : self::ID,
            'organization' => $organization, 'role' => isset($rows['role']) ? $rows['role']->getAttribute('role_key') : 'org.fremde-rolle',
            'action' => str_contains($uri, 'zuordnungen/') ? 'publish' : (str_contains($uri, 'zuweisungen/') ? 'revoke' : 'approve')];
        $url = '/'.ltrim((string) preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => (string) ($values[$m[1]] ?? (isset($rows[$m[1]]) ? $rows[$m[1]]->getKey() : self::ID)), $uri), '/');
        $nonce = 'einmalwert-nummer-1';
        $day = now()->addMonth()->toDateString();
        $body = match ($key) {
            'POST api/v1/access/staffing' => ['organization_id' => $organization, 'nonce' => $nonce, 'rights' => ['access.audit.hold']],
            'POST api/v1/access/proposals' => ['organization_id' => $organization, 'nonce' => $nonce, 'proposals' => [['sub' => 'anna', 'role' => 'reader', 'scopes' => ['organization' => $organization]]]],
            'POST api/v1/access/module-roles/people' => ['organization_id' => $organization, 'actor' => 'anna', 'subjects' => ['beat']],
            'POST api/v1/access/module-roles/steps' => ['organization_id' => $organization, 'actor' => 'anna', 'subject' => 'beat', 'role' => 'reader', 'action' => 'revoke', 'return_path' => '/'],
            'POST api/v1/accounts/status' => ['issuer' => config('ident.issuer'), 'accounts' => [['subject' => 'beat', 'organization_id' => $organization]]],
            'PUT api/v1/transitions/{transition}' => ['transition_id' => self::T, 'organization_id' => $organization, 'school_year' => now()->year + 1, 'state' => 'closed', 'sequence' => 9,
                'sending_organizations' => [], 'classes' => [], 'single_cases' => []],
            'POST api/v1/transitions/{transition}/claims' => ['organization_id' => $organization, 'claims' => [['claim_id' => self::ID, 'claim_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]]],
            'POST api/v1/transitions/{transition}/assignments' => ['organization_id' => $organization, 'nonce' => $nonce, 'assignments' => [['function_role' => 'transition.teacher', 'scope' => ['transition_class' => self::ID],
                'sending_organization' => self::ID, 'valid_until' => $day, 'sub' => 'anna']]],
            'POST portal/schule-waehlen' => ['organization' => $organization],
            'POST portal/schule/rollen/{role}/umbenennen' => ['name' => 'Neuer Name'],
            'POST portal/schule/personen/{membership}/rollen' => ['role' => 'pedagogy.teacher'],
            default => [],
        };
        if (in_array($key, ['GET api/v1/access/state', 'GET api/v1/access/assignments/{assignment}'], true)) {
            $url .= "?organization_id={$organization}";
        }
        if (! str_starts_with($uri, 'api/')) {
            return $this->call($method, $url, $body, [], [], ['HTTP_ACCEPT' => 'text/html']);
        }

        return $this->json($method, $url, $body, isset($with['token']) ? ['Authorization' => "Bearer {$with['token']}"] : []);
    }
}
